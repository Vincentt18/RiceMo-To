<?php
declare(strict_types=1);

/**
 * Plain helper functions used by services and pages. Composer autoloads classes only, so functions
 * live here (loaded by bootstrap.php) rather than next to the classes they wrap.
 */

/** True when "Continue with Google" is set up (GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET). */
function google_auth_enabled(): bool
{
    try {
        return GoogleAuthService::enabled();
    } catch (Throwable) {
        return false;
    }
}

/**
 * Cancels online orders left unpaid for PayMongoService::ABANDON_MINUTES, returns their stock and
 * emails the customer. Shared hosting has no cron, so ordinary requests call this (order list,
 * placing an order); it does the work at most once a minute for the whole site, whoever triggers it.
 * scripts/expire-unpaid-orders.php runs it from a scheduler with $throttle = false.
 * Never throws: a failure is logged and the next run tries again.
 * @return list<int> The orders that were cancelled.
 */
function expire_unpaid_online_orders(PDO $pdo, bool $throttle = true): array
{
    if (!PayMongoService::enabled()) return [];
    try {
        // One shared bucket ("0.0.0.0" = the whole site, not one visitor), one run per 60 seconds.
        if ($throttle && (new PublicApiRateLimiter($pdo))->consume('expire-unpaid-orders', '0.0.0.0', 1) !== null) {
            return [];
        }
        $cancelled = (new PayMongoService($pdo))->expireAbandonedIds();
        foreach ($cancelled as $orderId) {
            OrderNotificationService::queue($orderId, 'cancelled');
        }
        return $cancelled;
    } catch (Throwable $e) {
        error_log('Expiring unpaid online orders failed: ' . $e->getMessage());
        return [];
    }
}

/** True when customers can pay online (a PayMongo secret key is set). */
function paymongo_enabled(): bool
{
    return PayMongoService::enabled();
}

/** The site root (APP_URL, else this host) for links in payments and emails, from any page or API. */
function site_root_url(): string
{
    load_project_env();
    $configured = rtrim(trim((string)env_value('APP_URL')), '/');
    if (filter_var($configured, FILTER_VALIDATE_URL)) return $configured;
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return (request_is_https() ? 'https://' : 'http://') . $host;
}
