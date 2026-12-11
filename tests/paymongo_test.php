<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\paymongo_test.php
// Online payments: the checkout request, reading PayMongo's answers, webhook signatures, and
// recording a payment (amount must match, safe to repeat, late payments on cancelled orders).
require_once __DIR__ . '/../src/config/database.php';
require_once __DIR__ . '/../src/middleware/auth_guard.php';
require_once __DIR__ . '/../src/includes/http_client.php';
require_once __DIR__ . '/../src/services/Money.php';
require_once __DIR__ . '/../src/services/OrderStatusRules.php';
require_once __DIR__ . '/../src/services/OrderNotificationService.php';
require_once __DIR__ . '/../src/services/PayMongoService.php';
require_once __DIR__ . '/../src/includes/service_helpers.php';
date_default_timezone_set('Asia/Manila');

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

// ---- Checkout request -------------------------------------------------------------------------
$order = ['order_number' => 'RM261210ABC123', 'total' => '249.50', 'customer_name' => 'Ana Cruz', 'customer_phone' => '+639171234567', 'email' => 'ana@example.com'];
$payload = PayMongoService::checkoutPayload($order, 'https://ricemoto.example/', ['gcash', 'paymaya', 'card']);
$attributes = $payload['data']['attributes'];
$assertSame(24950, $attributes['line_items'][0]['amount'], 'Amount in centavos is the order total');
$assertSame(1, count($attributes['line_items']), 'One line for the whole order (discounts and fees included)');
$assertSame('PHP', $attributes['line_items'][0]['currency'], 'Philippine pesos');
$assertSame(['gcash', 'paymaya', 'card'], $attributes['payment_method_types'], 'Payment methods');
$assertSame('RM261210ABC123', $attributes['reference_number'], 'Order number as PayMongo reference');
$assertSame('https://ricemoto.example/customer/orders.php?number=RM261210ABC123&paid=1', $attributes['success_url'], 'Back to Track Order after paying');
$assertSame('https://ricemoto.example/customer/orders.php?number=RM261210ABC123&payment=cancelled', $attributes['cancel_url'], 'Back to Track Order when cancelled');
$assertSame('ana@example.com', $attributes['billing']['email'], 'Billing details prefilled');
$noEmail = PayMongoService::checkoutPayload(['email' => ''] + $order, 'https://ricemoto.example', ['gcash']);
$assertSame(false, isset($noEmail['data']['attributes']['billing']), 'No billing block without an email');
try {
    PayMongoService::checkoutPayload(['total' => '19.99'] + $order, 'https://x.example', ['gcash']);
    throw new RuntimeException('Order under ₱20 accepted');
} catch (DomainException) {
}

// ---- Reading checkout sessions ---------------------------------------------------------------
$paidSession = ['id' => 'cs_abc123', 'attributes' => [
    'reference_number' => 'RM261210ABC123',
    'payments' => [
        ['id' => 'pay_failed', 'attributes' => ['status' => 'failed', 'amount' => 24950, 'source' => ['type' => 'card']]],
        ['id' => 'pay_ok', 'attributes' => ['status' => 'paid', 'amount' => 24950, 'source' => ['type' => 'gcash']]],
    ],
]];
$read = PayMongoService::readSession($paidSession);
$assertSame(true, $read['paid'], 'Paid session');
$assertSame(24950, $read['amount'], 'Paid amount');
$assertSame('pay_ok', $read['payment_id'], 'The paid payment, not the failed one');
$assertSame('gcash', $read['method'], 'Paid with GCash');
$assertSame('GCash', PayMongoService::methodLabel('gcash'), 'Method label');
$unpaid = PayMongoService::readSession(['id' => 'cs_x', 'attributes' => ['payments' => []]]);
$assertSame(false, $unpaid['paid'], 'Session without payments is unpaid');
$assertSame(false, PayMongoService::readSession([])['paid'], 'Empty answer is unpaid');

// ---- Webhook signatures ----------------------------------------------------------------------
$secret = 'whsk_testsecret';
$body = '{"data":{"id":"evt_1"}}';
$now = 1765400000;
$sign = static fn(int $t, string $b, string $key): string => hash_hmac('sha256', $t . '.' . $b, $key);
$header = 't=' . $now . ',te=' . $sign($now, $body, $secret) . ',li=';
$assertSame(true, PayMongoService::verifySignature($header, $body, $secret, false, $now), 'Valid test-mode signature');
$assertSame(false, PayMongoService::verifySignature($header, $body, $secret, true, $now), 'Test signature is not a live signature');
$assertSame(false, PayMongoService::verifySignature($header, $body . ' ', $secret, false, $now), 'Changed body');
$assertSame(false, PayMongoService::verifySignature($header, $body, 'whsk_other', false, $now), 'Wrong secret');
$assertSame(false, PayMongoService::verifySignature($header, $body, $secret, false, $now + 3600), 'Old event (replay)');
$assertSame(false, PayMongoService::verifySignature('', $body, $secret, false, $now), 'No header');
$assertSame(false, PayMongoService::verifySignature($header, $body, '', false, $now), 'No secret configured');
$liveHeader = 't=' . $now . ',te=,li=' . $sign($now, $body, $secret);
$assertSame(true, PayMongoService::verifySignature($liveHeader, $body, $secret, true, $now), 'Valid live-mode signature');

// ---- Recording a payment (SQLite stands in for MySQL) ----------------------------------------
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
$pdo->sqliteCreateFunction('JSON_OBJECT', static fn(...$args): string => json_encode($args), -1);
$pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY, order_number TEXT, total TEXT, status TEXT, payment_method TEXT, payment_status TEXT, payment_reference TEXT, paid_via TEXT, paid_at TEXT)");
$pdo->exec('CREATE TABLE activity_logs (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, details_json TEXT)');
$pdo->exec("INSERT INTO orders VALUES (1, 'RM261210ABC123', '249.50', 'pending', 'online', 'unpaid', 'cs_abc123', NULL, NULL)");
$pdo->exec("INSERT INTO orders VALUES (2, 'RM261210WRONG1', '300.00', 'pending', 'online', 'unpaid', 'cs_wrong', NULL, NULL)");
$service = new class(new PayMongoService($pdo)) {
    public function __construct(private PayMongoService $inner) {}
    public function record(array $session): bool { return $this->inner->recordPayment($session); }
};
$status = static fn(int $id): array => $pdo->query('SELECT status,payment_status,paid_via FROM orders WHERE id=' . $id)->fetch();

$assertSame(true, $service->record($read), 'Payment recorded');
$assertSame(['status' => 'pending', 'payment_status' => 'paid', 'paid_via' => 'gcash'], $status(1), 'Order is paid with GCash');
$assertSame(true, $service->record($read), 'Recording again is harmless (webhook + return page)');
$assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM activity_logs WHERE action='online_payment_received'")->fetchColumn(), 'Logged once');

$assertSame(false, $service->record(['paid' => false] + $read), 'Unpaid session changes nothing');
$assertSame(false, $service->record(['id' => 'cs_unknown'] + $read), 'Unknown session changes nothing');
try {
    $service->record(['id' => 'cs_wrong', 'amount' => 100] + $read);
    throw new RuntimeException('Wrong amount accepted');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'does not match')) throw $e;
}
$assertSame('unpaid', $status(2)['payment_status'], 'Wrong amount leaves the order unpaid');

// Paid after the order was cancelled (abandoned, then paid late): the money must go back. Here
// PayMongo can't be reached (no key in tests), so the refund fails safely and the order waits on
// the dashboard as paid + cancelled, with the failure logged.
$pdo->exec("INSERT INTO orders VALUES (3, 'RM261210LATE01', '150.00', 'cancelled', 'online', 'unpaid', 'cs_late', NULL, NULL)");
$assertSame(false, $service->record(['id' => 'cs_late', 'amount' => 15000] + $read), 'Late payment is not a live order');
$assertSame(['status' => 'cancelled', 'payment_status' => 'paid', 'paid_via' => 'gcash'], $status(3), 'Late payment recorded for refund');
$assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM activity_logs WHERE action='online_refund_failed' AND entity_id=3")->fetchColumn(), 'Failed refund logged for the dashboard');

// ---- Abandoned online orders ------------------------------------------------------------------
// Unpaid online orders older than 30 minutes are cancelled and their stock returned. An order with a
// PayMongo session is checked with PayMongo first; when PayMongo can't be reached (no key in tests)
// it is kept for a later run rather than cancelled, since it may have been paid.
require_once __DIR__ . '/../src/services/InventoryService.php';
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
$db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT, payment_method TEXT, payment_status TEXT, payment_reference TEXT, created_at TEXT, cancelled_at TEXT)');
$db->exec('CREATE TABLE order_status_history (id INTEGER PRIMARY KEY, order_id INTEGER, status TEXT, changed_by INTEGER)');
$db->exec('CREATE TABLE activity_logs (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, details_json TEXT)');
$db->exec('CREATE TABLE ingredients (id INTEGER PRIMARY KEY, quantity REAL)');
$db->exec('CREATE TABLE inventory_logs (id INTEGER PRIMARY KEY, ingredient_id INTEGER, order_id INTEGER, user_id INTEGER, action TEXT, quantity REAL, note TEXT)');
$db->exec('INSERT INTO ingredients VALUES (1, 10)');
$now = strtotime('2026-12-10 12:00:00');
$at = static fn(int $minutesAgo): string => date('Y-m-d H:i:s', $now - $minutesAgo * 60);
$addOrder = static function (int $id, string $status, string $method, string $payStatus, ?string $ref, int $minutesAgo) use ($db, $at): void {
    $db->prepare('INSERT INTO orders (id,status,payment_method,payment_status,payment_reference,created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$id, $status, $method, $payStatus, $ref, $at($minutesAgo)]);
};
$addOrder(10, 'pending', 'online', 'unpaid', null, 45);         // abandoned before a PayMongo page was made
$db->exec("INSERT INTO inventory_logs (ingredient_id,order_id,action,quantity) VALUES (1, 10, 'deduction', 3)");
$db->exec('UPDATE ingredients SET quantity = 7 WHERE id = 1');
$addOrder(11, 'pending', 'online', 'unpaid', null, 10);         // still inside the 30 minutes
$addOrder(12, 'pending', 'online', 'paid', 'cs_paid', 45);      // paid
$addOrder(13, 'pending', 'cod', 'unpaid', null, 45);            // cash: pays on delivery
$addOrder(14, 'confirmed', 'online', 'unpaid', null, 45);       // already past pending
$addOrder(15, 'pending', 'online', 'unpaid', 'cs_unchecked', 45); // PayMongo unreachable: keep
$orderState = static fn(int $id): string => (string)$db->query('SELECT status FROM orders WHERE id=' . $id)->fetchColumn();

$expired = (new PayMongoService($db))->expireAbandonedIds(5, $now);
$assertSame([10], $expired, 'Only the abandoned unpaid online order is cancelled');
$assertSame('cancelled', $orderState(10), 'Abandoned order cancelled');
$assertSame(false, $db->query('SELECT cancelled_at FROM orders WHERE id=10')->fetchColumn() === null, 'Cancellation time recorded');
$assertSame(10.0, (float)$db->query('SELECT quantity FROM ingredients WHERE id=1')->fetchColumn(), 'Reserved stock returned');
$assertSame(1, (int)$db->query("SELECT COUNT(*) FROM order_status_history WHERE order_id=10 AND status='cancelled'")->fetchColumn(), 'Status history updated');
$assertSame(1, (int)$db->query("SELECT COUNT(*) FROM activity_logs WHERE action='online_payment_abandoned' AND entity_id=10")->fetchColumn(), 'Logged as abandoned');
foreach ([11 => 'pending', 12 => 'pending', 13 => 'pending', 14 => 'confirmed', 15 => 'pending'] as $id => $expected) {
    $assertSame($expected, $orderState($id), 'Order ' . $id . ' left alone');
}
$assertSame([], (new PayMongoService($db))->expireAbandonedIds(5, $now), 'Running again changes nothing');
$assertSame(10.0, (float)$db->query('SELECT quantity FROM ingredients WHERE id=1')->fetchColumn(), 'Stock not returned twice');
$assertSame([11], (new PayMongoService($db))->expireAbandonedIds(5, $now + 25 * 60), 'The newer order expires once its 30 minutes pass');

// ---- Order update emails ---------------------------------------------------------------------
$message = static fn(string $status, string $type, string $payStatus = 'unpaid', string $method = 'cod'): ?array
    => OrderNotificationService::message($status, $type, 'RM1', $payStatus, $method);
$assertSame(null, $message('pending', 'delivery'), 'No email for a new order (the customer just placed it)');
$assertSame(null, $message('preparing', 'delivery'), 'No email for every small step');
$assertSame(null, $message('ready', 'delivery'), 'Delivery orders: "on the way" is the next email, not "ready"');
$assertSame('Ready for pickup!', $message('ready', 'takeout')['heading'], 'Takeout ready');
$assertSame(true, str_contains(implode(' ', $message('out_for_delivery', 'delivery')['lines']), 'prepare the cash'), 'Cash reminder for COD');
$assertSame(true, str_contains(implode(' ', $message('out_for_delivery', 'delivery', 'paid', 'online')['lines']), 'already paid'), 'No cash reminder when paid online');
$assertSame('Rate your order', $message('completed', 'delivery')['button'], 'Delivered email links to rating');
$assertSame(true, str_contains(implode(' ', $message('cancelled', 'delivery', 'paid', 'online')['lines']), 'refunded'), 'Cancelled + paid online mentions the refund');
$assertSame(true, str_contains(implode(' ', $message('cancelled', 'delivery', 'unpaid', 'online')['lines']), 'No payment was taken'), 'Abandoned online order');
$assertSame(false, str_contains(implode(' ', $message('cancelled', 'delivery')['lines']), 'refund'), 'Cash order: no refund talk');

echo "PayMongo and order email tests passed.\n";
