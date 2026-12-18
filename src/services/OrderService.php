<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/rider_availability.php';

/**
 * Placing, cancelling and moving orders through the kitchen. Used by the order API endpoints;
 * needs the web bootstrap (store hours, policy and expiry helpers).
 *
 * Every change is one transaction: stock, the order row, its status history and the activity log
 * are saved together or not at all. PayMongo is called only outside a transaction, so no order
 * row stays locked during a network call.
 *
 * Errors: InvalidArgumentException/DomainException for a request that can't be done (messages
 * are safe to show), NotFoundException, PaymentGatewayException. See ServiceExceptions.php.
 */
final class OrderService
{
    public const ORDER_TYPES = ['delivery', 'takeout', 'dine_in'];
    public const PAYMENT_METHODS = ['cod', 'sandbox', 'online'];
    public const KITCHEN_STATUSES = ['confirmed', 'preparing', 'ready', 'out_for_delivery', 'completed', 'cancelled'];
    private const MAX_LINES = 40;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Places an order from a checkout (customer) or the counter (staff, admin). Prices, fees and
     * discounts are worked out here from the database; prices sent by the browser are ignored.
     * Stock is reserved straight away. An online order also gets a PayMongo payment page; if
     * none can be made the order is cancelled again and PaymentGatewayException is thrown.
     *
     * @param array<string, mixed> $user the signed-in user (id, role, name)
     * @param array<string, mixed> $data the checkout request
     * @return array{order_id:int, order_number:string, total:string, tracking_url:string, payment_url:?string}
     */
    public function place(array $user, array $data): array
    {
        $userId = (int)$user['id'];
        $isCustomer = $user['role'] === 'customer';
        // Free stock still held by abandoned online orders before this order checks availability.
        expire_unpaid_online_orders($this->pdo);

        if ($isCustomer && ($data['accept_legal'] ?? false) !== true) {
            throw new InvalidArgumentException('Please accept the Privacy Notice and Terms to place your order.');
        }
        $items = $data['items'] ?? [];
        if (!is_array($items) || !$items || count($items) > self::MAX_LINES) {
            throw new InvalidArgumentException('Add at least one menu item');
        }
        $type = $data['order_type'] ?? 'delivery';
        $payment = $data['payment_method'] ?? 'cod';
        if (!in_array($type, self::ORDER_TYPES, true) || !in_array($payment, self::PAYMENT_METHODS, true)) {
            throw new InvalidArgumentException('Invalid order or payment type');
        }
        if ($payment === 'online' && (!PayMongoService::enabled() || !$isCustomer)) {
            throw new InvalidArgumentException('Online payment is not available right now. Please choose cash.');
        }
        $sandboxEnabled = payment_sandbox_enabled();
        if ($payment === 'sandbox' && !$sandboxEnabled) {
            throw new InvalidArgumentException('Demo online payment is disabled');
        }
        $name = trim((string)($data['customer_name'] ?? $user['name']));
        if ($name === '' || strlen($name) > 120) {
            throw new InvalidArgumentException('A valid customer name and phone number are required');
        }
        $phoneInput = trim((string)($data['customer_phone'] ?? ''));
        if (!$isCustomer && $type !== 'delivery' && in_array(strtoupper($phoneInput), ['', 'N/A'], true)) {
            // A walk-in sale at the counter needs no phone (older POS pages send "N/A"); a delivery
            // does, so the rider can call.
            $phone = '';
        } else {
            try {
                $phone = CheckoutQuoteService::normalizePhilippinePhone($phoneInput);
            } catch (InvalidArgumentException $e) {
                throw new InvalidFieldException('customer_phone', $e->getMessage(), $e);
            }
        }

        $quoteService = new CheckoutQuoteService($this->pdo);
        // Geocoding and routing happen before the transaction (they may call other services).
        $preparedDelivery = $quoteService->prepareDelivery($data, true);

        $placed = Transaction::run($this->pdo, function () use ($quoteService, $preparedDelivery, $data, $userId, $isCustomer, $type, $payment, $sandboxEnabled, $name, $phone): array {
            $this->assertStoreOpen();
            $quote = $quoteService->quote($data, $preparedDelivery, $isCustomer ? $userId : null);
            $isDelivery = $type === 'delivery';
            // The road route the fee was based on, shown to the rider and the customer later.
            $routeJson = $isDelivery && $quote['delivery_lat'] !== null
                ? DeliveryService::encodeRoute($quote['route_path'] ?? null, $quote['duration_minutes'] ?? null)
                : null;
            $notes = $this->orderNotes($data, $isDelivery);
            $total = (string)$quote['total'];

            $paymentStatus = $payment === 'sandbox' && $sandboxEnabled ? 'paid' : 'unpaid';
            // A POS sale is paid on the spot, in cash or by GCash (pos_payment).
            $counter = null;
            if (!$isCustomer && !empty($data['pos_cash'])) {
                $counter = $this->counterPayment($data, $payment, $total);
                $paymentStatus = 'paid';
            }

            $created = $this->createOrder($quote, [
                'user_id' => $isCustomer ? $userId : null, 'created_by' => $isCustomer ? null : $userId,
                'order_type' => $type, 'payment_method' => $payment, 'payment_status' => $paymentStatus,
                'customer_name' => $name, 'customer_phone' => $phone, 'delivery_route_json' => $routeJson, 'notes' => $notes,
            ], $userId, false);
            if ($counter !== null) {
                $this->pdo->prepare('UPDATE orders SET paid_via=?,paid_at=NOW(),counter_reference=? WHERE id=?')
                    ->execute([$counter['via'], $counter['reference'], $created['order_id']]);
            }
            $this->log($userId, 'order_created', $created['order_id']);
            if ($isCustomer) {
                record_policy_acceptance($this->pdo, $userId, 'checkout', $created['order_id']);
            }
            return $created + ['total' => $total];
        });

        $placed['tracking_url'] = '/customer/orders.php?number=' . rawurlencode($placed['order_number']);
        $placed['payment_url'] = $payment === 'online' ? $this->startOnlinePayment($placed['order_id'], $userId) : null;
        return $placed;
    }

    /**
     * A diner orders from a table's QR page (no account, a name only). The order joins the table's
     * open bill (a new one is opened if there is none) and is paid at the counter later
     * (TableService::settle). A phone's first order at a table waits in New for staff to accept;
     * once one of its orders was accepted, its later orders in the same sitting go straight to the
     * kitchen, so a QR photographed and used elsewhere can't send food without staff seeing it.
     *
     * @param array<string, mixed> $data items, customer_name, notes, accept_legal
     * @return array{order_id:int, order_number:string, total:string, status:string}
     */
    public function placeTableOrder(int $tableId, string $guestTokenHash, array $data): array
    {
        if (($data['accept_legal'] ?? false) !== true) {
            throw new InvalidArgumentException('Please accept the Privacy Notice and Terms to place your order.');
        }
        $items = $data['items'] ?? [];
        if (!is_array($items) || !$items || count($items) > self::MAX_LINES) {
            throw new InvalidArgumentException('Add at least one menu item');
        }
        $name = trim((string)preg_replace('/\s+/u', ' ', (string)($data['customer_name'] ?? '')));
        if ($name === '' || mb_strlen($name) > 60) {
            throw new InvalidFieldException('customer_name', 'Enter your name (up to 60 characters) so we know whose order it is.');
        }
        if (preg_match('/^[a-f0-9]{64}$/', $guestTokenHash) !== 1) {
            throw new InvalidArgumentException('Open this table’s page again by scanning its QR code.');
        }
        // Only the meals: no promo codes, delivery details or payment choices at a table.
        $request = ['order_type' => 'dine_in', 'items' => $items, 'notes' => $data['notes'] ?? ''];
        $quoteService = new CheckoutQuoteService($this->pdo);
        $prepared = $quoteService->prepareDelivery(['order_type' => 'dine_in'], false);

        return Transaction::run($this->pdo, function () use ($tableId, $guestTokenHash, $request, $name, $quoteService, $prepared): array {
            $this->assertStoreOpen();
            if (!(int)$this->pdo->query('SELECT qr_ordering_enabled FROM store_settings WHERE id=1')->fetchColumn()) {
                throw new DomainException('Ordering from the table is not available right now. Please order at the counter.');
            }
            // Locking the table makes two diners' first orders share one bill instead of opening two.
            $table = $this->pdo->prepare('SELECT id,is_active FROM dining_tables WHERE id=? FOR UPDATE');
            $table->execute([$tableId]);
            $tableRow = $table->fetch();
            if (!$tableRow || !(int)$tableRow['is_active']) {
                throw new DomainException('This table can’t take orders. Please ask a staff member.');
            }
            $open = $this->pdo->prepare('SELECT id FROM table_sessions WHERE table_id=? AND closed_at IS NULL ORDER BY id DESC LIMIT 1');
            $open->execute([$tableId]);
            $sessionId = (int)$open->fetchColumn();
            if ($sessionId === 0) {
                $this->pdo->prepare('INSERT INTO table_sessions (table_id) VALUES (?)')->execute([$tableId]);
                $sessionId = (int)$this->pdo->lastInsertId();
            }
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM orders WHERE table_session_id=?');
            $count->execute([$sessionId]);
            if ((int)$count->fetchColumn() >= TableService::MAX_ORDERS_PER_BILL) {
                throw new DomainException('This table has a lot of orders already. Please ask a staff member to help.');
            }
            $accepted = $this->pdo->prepare("SELECT EXISTS(SELECT 1 FROM orders WHERE table_session_id=? AND guest_token_hash=? AND status NOT IN ('pending','cancelled'))");
            $accepted->execute([$sessionId, $guestTokenHash]);
            $straightThrough = (bool)$accepted->fetchColumn();

            $quote = $quoteService->quote($request, $prepared, null);
            $created = $this->createOrder($quote, [
                'user_id' => null, 'created_by' => null, 'order_type' => 'dine_in', 'payment_method' => 'cod', 'payment_status' => 'unpaid',
                'customer_name' => $name, 'customer_phone' => '', 'delivery_route_json' => null, 'notes' => $this->orderNotes($request, false),
                'table_session_id' => $sessionId, 'guest_token_hash' => $guestTokenHash,
            ], null, $straightThrough);
            record_guest_policy_acceptance($this->pdo, $created['order_id']);
            return $created +['total' => (string)$quote['total'], 'status' => $straightThrough ? 'confirmed' : 'pending'];
        });
    }

    /**
     * Saves a priced order (see CheckoutQuoteService::quote): the order, its items, the stock it
     * reserves and its first status. $confirmed: it skips New and goes straight to the kitchen.
     *
     * @param array<string, mixed> $quote
     * @param array<string, mixed> $order columns: user_id, created_by, order_type, payment_method,
     *        payment_status, customer_name, customer_phone, delivery_route_json, notes, and for a table
     *        order table_session_id and guest_token_hash
     * @return array{order_id:int, order_number:string}
     */
    private function createOrder(array $quote, array $order, ?int $actorId, bool $confirmed): array
    {
        $isDelivery = $order['order_type'] === 'delivery';
        $number = 'RM' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
        $this->pdo->prepare('INSERT INTO orders (order_number,user_id,created_by,table_session_id,guest_token_hash,order_type,status,payment_method,payment_status,subtotal,discount,delivery_fee,total,promo_code,customer_name,customer_phone,delivery_address,delivery_lat,delivery_lng,delivery_distance_km,delivery_route_json,notes,confirmed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,IF(?,NOW(),NULL))')
            ->execute([
                $number, $order['user_id'], $order['created_by'], $order['table_session_id'] ?? null, $order['guest_token_hash'] ?? null,
                $order['order_type'], $confirmed ? 'confirmed' : 'pending', $order['payment_method'], $order['payment_status'],
                $quote['subtotal'], $quote['discount'], $quote['delivery_fee'] ?? '0.00', $quote['total'], $quote['promo_code'] ?: null,
                $order['customer_name'], $order['customer_phone'], $isDelivery ? $quote['delivery_address'] : null,
                $isDelivery ? $quote['delivery_lat'] : null, $isDelivery ? $quote['delivery_lng'] : null,
                $quote['distance_km'], $order['delivery_route_json'], $order['notes'], $confirmed ? 1 : 0,
            ]);
        $orderId = (int)$this->pdo->lastInsertId();
        $insertItem = $this->pdo->prepare('INSERT INTO order_items (order_id,menu_item_id,item_name,quantity,unit_price,line_total,options_json) VALUES (?,?,?,?,?,?,?)');
        foreach ($quote['lines'] as $line) {
            $insertItem->execute([$orderId, $line['id'], $line['name'], $line['quantity'], $line['unit_price'], $line['line_total'], json_encode($line['options'])]);
        }
        try {
            $inventory = new InventoryService($this->pdo);
            $inventory->assertOrderIngredientsAboveThreshold($orderId);
            $inventory->deductForOrder($orderId, (int)$actorId, 'Order placed; stock reserved');
        } catch (InventoryException $e) {
            throw new DomainException($e->getMessage(), 0, $e);
        }
        $this->recordStatus($orderId, 'pending', $actorId);
        if ($confirmed) {
            $this->recordStatus($orderId, 'confirmed', $actorId);
        }
        return ['order_id' => $orderId, 'order_number' => $number];
    }

    /**
     * A customer cancels their own order while it is still pending. Stock goes back, and an
     * online payment already made is refunded.
     *
     * @return array{status:string, payment_status?:string, message?:string}
     */
    public function cancelByCustomer(int $userId, string $orderNumber): array
    {
        $order = Transaction::run($this->pdo, function () use ($userId, $orderNumber): array {
            $stmt = $this->pdo->prepare('SELECT id,status,payment_method,payment_status FROM orders WHERE order_number=? AND user_id=? FOR UPDATE');
            $stmt->execute([$orderNumber, $userId]);
            $order = $stmt->fetch();
            if (!$order) {
                throw new NotFoundException('That order could not be found in your account.');
            }
            if ($order['status'] !== 'pending') {
                throw new DomainException('This order can only be cancelled while it is pending. Please contact the store for help.');
            }
            $orderId = (int)$order['id'];
            (new InventoryService($this->pdo))->restoreForOrder($orderId, $userId);
            $this->pdo->prepare("UPDATE orders SET status='cancelled',cancelled_at=NOW() WHERE id=? AND status='pending'")->execute([$orderId]);
            $this->recordStatus($orderId, 'cancelled', $userId);
            $this->log($userId, 'order_cancelled_by_customer', $orderId);
            return $order;
        });

        $result = ['status' => 'cancelled'];
        // Paid online already: the money goes back automatically (or an admin finishes it from the dashboard).
        if ($order['payment_method'] === 'online' && $order['payment_status'] === 'paid') {
            $refunded = (new PayMongoService($this->pdo))->refund((int)$order['id'], $userId, 'Cancelled by the customer');
            $result['payment_status'] = $refunded ? 'refunded' : 'paid';
            $result['message'] = $refunded
                ? 'Your order was cancelled and your payment is being refunded. Refunds usually appear within 5 to 10 business days.'
                : 'Your order was cancelled. We will refund your online payment shortly.';
        }
        return $result;
    }

    /**
     * The kitchen moves an order on (see OrderStatusRules for which steps are allowed), assigns
     * or changes its rider, or cancels it. Cancelling returns the stock and refunds an online
     * payment. The customer is emailed about the new status.
     *
     * @param array<string, mixed> $user the staff member or admin
     * @return array{status:string, notice?:string}
     */
    public function changeStatus(array $user, int $orderId, string $next, ?int $requestedRider): array
    {
        if ($orderId < 1 || !in_array($next, self::KITCHEN_STATUSES, true)) {
            throw new InvalidArgumentException('Invalid order status');
        }
        $userId = (int)$user['id'];
        if ($next !== 'cancelled') {
            $this->syncUnpaidOnlinePayment($orderId);
        }

        [$order, $isReassign] = Transaction::run($this->pdo, function () use ($orderId, $next, $requestedRider, $userId): array {
            $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
            $stmt->execute([$orderId]);
            $order = $stmt->fetch();
            if (!$order) {
                throw new DomainException('Order not found');
            }
            $riderId = $order['rider_id'] !== null ? (int)$order['rider_id'] : null;
            $plan = OrderStatusRules::plan((string)$order['order_type'], (string)$order['status'], (string)$order['payment_method'], $next, $riderId, $requestedRider, (string)$order['payment_status']);

            $inventory = new InventoryService($this->pdo);
            // Orders placed before stock was reserved at checkout are deducted on confirmation.
            if ($next === 'confirmed' && !$inventory->hasDeductionsForOrder($orderId)) {
                try {
                    $inventory->deductForOrder($orderId, $userId);
                } catch (InventoryException $e) {
                    throw new DomainException($e->getMessage(), 0, $e);
                }
            }
            if ($next === 'cancelled') {
                $inventory->restoreForOrder($orderId, $userId);
            }
            if ($plan['needs_rider']) {
                $this->assertRiderAssignable((int)$requestedRider);
                $riderId = $requestedRider;
            }
            // A table's orders are paid together when the counter settles its bill, not one by one.
            $markPaid = $plan['mark_paid'] && $order['table_session_id'] === null;
            $this->pdo->prepare("UPDATE orders SET status=?,rider_id=?,payment_status=IF(?,'paid',payment_status),confirmed_at=IF(?='confirmed',NOW(),confirmed_at),completed_at=IF(?='completed',NOW(),completed_at),cancelled_at=IF(?='cancelled',NOW(),cancelled_at) WHERE id=?")
                ->execute([$next, $riderId, $markPaid ? 1 : 0, $next, $next, $next, $orderId]);
            $this->recordStatus($orderId, $next, $userId);
            if ($plan['is_reassign']) {
                $this->pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,'order_rider_reassigned','order',?,JSON_OBJECT('from_rider',?,'to_rider',?))")
                    ->execute([$userId, $orderId, $order['rider_id'], $riderId]);
            } else {
                $this->log($userId, 'order_status_' . $next, $orderId);
            }
            return [$order, $plan['is_reassign']];
        });

        $result = ['status' => $next];
        // A cancelled order that was paid online gets its money back automatically.
        if ($next === 'cancelled' && $order['payment_method'] === 'online' && $order['payment_status'] === 'paid') {
            $refunded = (new PayMongoService($this->pdo))->refund($orderId, $userId, 'Cancelled by the store');
            $result['notice'] = $refunded
                ? 'The online payment of ₱' . Money::display((string)$order['total']) . ' is being refunded to the customer.'
                : 'The online payment could not be refunded automatically. An admin can finish it from the dashboard.';
        }
        if (!$isReassign) {
            OrderNotificationService::queue($orderId, $next);
        }
        return $result;
    }

    private function assertStoreOpen(): void
    {
        $store = $this->pdo->query('SELECT is_open, open_time, close_time, business_hours FROM store_settings WHERE id=1 LOCK IN SHARE MODE')->fetch();
        if ($store && store_is_effectively_open($store)) {
            return;
        }
        $hours = $store ? store_hours_label($store) : '';
        throw new DomainException('The store is currently closed' . ($hours !== '' ? ' (Business hours: ' . $hours . ')' : ''));
    }

    /**
     * Landmark (deliveries only) and kitchen notes, saved together in orders.notes.
     * @param array<string, mixed> $data
     */
    private function orderNotes(array $data, bool $isDelivery): string
    {
        $notes = trim((string)($data['notes'] ?? ''));
        $landmark = $isDelivery ? trim((string)($data['landmark_instructions'] ?? '')) : '';
        if (strlen($notes) > 500 || strlen($landmark) > 300) {
            throw new InvalidArgumentException('Notes must be 500 characters or fewer and delivery instructions 300 characters or fewer');
        }
        $saved = implode("\n", array_filter([
            $landmark !== '' ? 'Landmark / delivery instructions: ' . $landmark : '',
            $notes !== '' ? 'Kitchen notes: ' . $notes : '',
        ]));
        if (strlen($saved) > 500) {
            throw new InvalidArgumentException('Combined delivery instructions and kitchen notes must be 500 characters or fewer');
        }
        return $saved;
    }

    /**
     * How a POS sale was paid (CounterPayment): cash must cover the total; GCash may carry the
     * reference number from the customer's GCash message.
     *
     * @param array<string, mixed> $data
     * @return array{via:string, reference:?string}
     */
    private function counterPayment(array $data, string $payment, string $total): array
    {
        $method = CounterPayment::method($data['pos_payment'] ?? null);
        if ($payment !== 'cod') {
            throw new InvalidArgumentException('A counter sale is paid in cash or by GCash.');
        }
        if ($method === CounterPayment::CASH) {
            $this->assertCashCoversTotal($data['cash_received'] ?? null, $payment, $total);
            return ['via' => CounterPayment::CASH, 'reference' => null];
        }
        return ['via' => CounterPayment::GCASH, 'reference' => CounterPayment::reference($data['payment_reference'] ?? null)];
    }

    /** Counter (POS) sale paid in cash: the cash handed over must cover the total. */
    private function assertCashCoversTotal(mixed $cashReceived, string $payment, string $total): void
    {
        if (!is_string($cashReceived) && !is_int($cashReceived) && !is_float($cashReceived)) {
            throw new InvalidArgumentException('Enter a valid cash amount.');
        }
        if ($payment !== 'cod' || Money::toCents((string)$cashReceived) < Money::toCents($total)) {
            throw new InvalidArgumentException('Cash received must cover the order total');
        }
    }

    /**
     * Makes the PayMongo payment page for a new online order. If that fails, the order is
     * cancelled and its stock returned, so nothing waits for a payment that can't happen.
     */
    private function startOnlinePayment(int $orderId, int $userId): string
    {
        try {
            return (new PayMongoService($this->pdo))->createCheckout($orderId);
        } catch (Throwable $e) {
            if (!$e instanceof DomainException) {
                report_error($e);
            }
            Transaction::run($this->pdo, function () use ($orderId, $userId): void {
                (new InventoryService($this->pdo))->restoreForOrder($orderId, $userId);
                $this->pdo->prepare("UPDATE orders SET status='cancelled',cancelled_at=NOW() WHERE id=?")->execute([$orderId]);
                $this->recordStatus($orderId, 'cancelled', null);
                $this->log($userId, 'online_checkout_failed', $orderId);
            });
            throw new PaymentGatewayException(
                $e instanceof DomainException ? $e->getMessage() : 'Online payment is unavailable right now. Please try again or choose cash.',
                0,
                $e
            );
        }
    }

    /**
     * An online order paid while PayMongo's webhook couldn't reach us: ask PayMongo before the
     * kitchen moves it on. A failed check only logs; the webhook or a later check catches up.
     */
    private function syncUnpaidOnlinePayment(int $orderId): void
    {
        if (!PayMongoService::enabled()) {
            return;
        }
        try {
            $check = $this->pdo->prepare("SELECT 1 FROM orders WHERE id=? AND payment_method='online' AND payment_status='unpaid'");
            $check->execute([$orderId]);
            if ($check->fetchColumn()) {
                (new PayMongoService($this->pdo))->syncOrder($orderId);
            }
        } catch (Throwable $e) {
            error_log('PayMongo check before status change failed: ' . $e->getMessage());
        }
    }

    private function assertRiderAssignable(int $riderId): void
    {
        $stmt = $this->pdo->prepare('SELECT u.id FROM users u WHERE u.id=? AND ' . RIDER_ASSIGNABLE_SQL);
        $stmt->execute([$riderId]);
        if (!$stmt->fetch()) {
            throw new DomainException('That rider is offline, on a break, or no longer available. Choose another rider.');
        }
    }

    private function recordStatus(int $orderId, string $status, ?int $userId): void
    {
        $this->pdo->prepare('INSERT INTO order_status_history (order_id,status,changed_by) VALUES (?,?,?)')->execute([$orderId, $status, $userId]);
    }

    private function log(int $userId, string $action, int $orderId): void
    {
        $this->pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,?,'order',?)")->execute([$userId, $action, $orderId]);
    }
}
