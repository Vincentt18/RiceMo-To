<?php
declare(strict_types=1);

/**
 * Emails customers when their order moves on: confirmed, ready for pickup, on the way,
 * delivered/completed (with a link to rate it) and cancelled by the store.
 *
 * - Only for orders placed from a customer account with a verified email, and only if the
 *   customer has not turned order emails off on their Profile page (users.order_emails).
 * - Sending happens after the page has answered (a shutdown function), so a slow or broken mail
 *   server never slows down or fails the kitchen's status change. Failures go to the error log.
 * - Phone/desktop notifications while the site or app is open are handled in assets/js/orders/notifications.js.
 */
final class OrderNotificationService
{
    /** @var list<array{0:int,1:string}> */
    private static array $queue = [];
    private static bool $shutdownRegistered = false;

    /**
     * What to tell the customer about a status, or null when no email is sent for it.
     * @return array{subject:string, heading:string, lines:list<string>, button:?string}|null
     */
    public static function message(string $status, string $orderType, string $orderNumber, string $paymentStatus = 'unpaid', string $paymentMethod = 'cod'): ?array
    {
        $isDelivery = $orderType === 'delivery';
        return match ($status) {
            'confirmed' => [
                'subject' => "We’ve got your order {$orderNumber}",
                'heading' => 'Your order is confirmed',
                'lines' => ['The kitchen has confirmed your order and will start cooking it shortly.'],
                'button' => 'Track your order',
            ],
            'ready' => $isDelivery ? null : [
                'subject' => "Order {$orderNumber} is ready",
                'heading' => $orderType === 'takeout' ? 'Ready for pickup!' : 'Your meal is ready!',
                'lines' => [$orderType === 'takeout'
                    ? 'Your order is ready. Show your order number at the counter to pick it up.'
                    : 'Your order is ready to be served.'],
                'button' => 'View your order',
            ],
            'out_for_delivery' => [
                'subject' => "Order {$orderNumber} is on the way",
                'heading' => 'Your rider is on the way',
                'lines' => [
                    'Your order has left the kitchen and is on its way to you.',
                    $paymentMethod === 'cod' && $paymentStatus !== 'paid' ? 'Please prepare the cash payment for the rider.' : 'It is already paid. Just enjoy!',
                ],
                'button' => 'Follow your rider',
            ],
            'completed' => [
                'subject' => $isDelivery ? "Order {$orderNumber} was delivered" : "Thanks for your order {$orderNumber}",
                'heading' => $isDelivery ? 'Delivered. Enjoy your meal!' : 'Thank you!',
                'lines' => ['We hope you enjoy it. How was everything? Rating your order takes a few seconds and helps our kitchen.'],
                'button' => 'Rate your order',
            ],
            'cancelled' => [
                'subject' => "Order {$orderNumber} was cancelled",
                'heading' => 'Your order was cancelled',
                'lines' => array_values(array_filter([
                    'We’re sorry, your order has been cancelled.',
                    $paymentMethod === 'online' && in_array($paymentStatus, ['paid', 'refunded'], true)
                        ? 'Your online payment is being refunded to the account you paid with. Refunds usually appear within 5 to 10 business days.'
                        : ($paymentMethod === 'online' ? 'No payment was taken.' : null),
                    'If you have questions, reply to this email or contact the store.',
                ])),
                'button' => 'View your orders',
            ],
            default => null,
        };
    }

    /** Sends the email for this status once the current request has finished. */
    public static function queue(int $orderId, string $status): void
    {
        self::$queue[] = [$orderId, $status];
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /** @internal Runs at shutdown. */
    public static function flush(): void
    {
        $queue = self::$queue;
        self::$queue = [];
        if (!$queue) return;
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request(); // let the browser have its answer first (PHP-FPM hosts)
        }
        foreach ($queue as [$orderId, $status]) {
            try {
                self::send(db(), $orderId, $status);
            } catch (Throwable $e) {
                error_log('Order update email failed for order ' . $orderId . ' (' . $status . '): ' . $e->getMessage());
            }
        }
    }

    public static function send(PDO $pdo, int $orderId, string $status): void
    {
        if (!MailService::isConfigured()) return;
        $order = self::recipient($pdo, $orderId);
        if (!$order) return;
        $message = self::message($status, (string)$order['order_type'], (string)$order['order_number'], (string)$order['payment_status'], (string)$order['payment_method']);
        if (!$message) return;

        $url = site_root_url() . '/customer/orders.php?number=' . rawurlencode((string)$order['order_number']);
        $firstName = strtok(trim((string)$order['name']), ' ') ?: 'there';
        $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $p = '<p style="margin:0 0 16px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#374151;">';
        $html = $p . 'Hi ' . $esc($firstName) . ',</p>';
        foreach ($message['lines'] as $line) {
            $html .= $p . $esc($line) . '</p>';
        }
        $html .= $p . 'Order <strong>' . $esc((string)$order['order_number']) . '</strong> · ₱' . $esc(Money::display((string)$order['total'])) . '</p>';
        if ($message['button'] !== null) {
            $html .= '<p style="margin:0 0 22px;"><a href="' . $esc($url) . '" style="display:inline-block;padding:13px 22px;border-radius:999px;background-color:#F59E0B;color:#2B2A27;font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:700;text-decoration:none;">' . $esc($message['button']) . '</a></p>';
        }
        $html .= '<p style="margin:0;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.6;color:#6B7280;">Don’t want these emails? Turn off order updates on your <a href="' . $esc(site_root_url() . '/profile.php') . '" style="color:#92400E;">Profile</a> page.</p>';

        $text = "Hi {$firstName},\n\n" . implode("\n\n", $message['lines'])
            . "\n\nOrder {$order['order_number']} · ₱" . Money::display((string)$order['total'])
            . ($message['button'] !== null ? "\n\n{$message['button']}: {$url}" : '')
            . "\n\nDon’t want these emails? Turn off order updates on your Profile page: " . site_root_url() . '/profile.php';

        $store = $pdo->query('SELECT address,business_hours,contact_email FROM store_settings WHERE id=1')->fetch() ?: [];
        MailService::send(
            (string)$order['email'],
            (string)$order['name'],
            $message['subject'],
            $text,
            EmailTemplate::render($message['heading'], $message['subject'], $html, $store, MailService::logoUrl())
        );
    }

    /** The order and its customer, if they should get order emails. */
    private static function recipient(PDO $pdo, int $orderId): ?array
    {
        $sql = "SELECT o.order_number,o.order_type,o.total,o.payment_method,o.payment_status,u.name,u.email%s
                FROM orders o JOIN users u ON u.id=o.user_id
                WHERE o.id=? AND u.role='customer' AND u.is_active=1 AND u.email_verified_at IS NOT NULL";
        try {
            $stmt = $pdo->prepare(sprintf($sql, ',u.order_emails'));
            $stmt->execute([$orderId]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S22') throw $e; // database not upgraded yet: everyone gets emails
            $stmt = $pdo->prepare(sprintf($sql, ',1 AS order_emails'));
            $stmt->execute([$orderId]);
        }
        $row = $stmt->fetch();
        return $row && (int)$row['order_emails'] === 1 ? $row : null;
    }
}
