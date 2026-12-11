<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// PayMongo webhook (event: checkout_session.payment.paid). Set it up in the PayMongo dashboard
// (Developers → Webhooks) with the URL https://YOUR-SITE/api/payments/webhook.php and put the
// webhook's secret key (whsk_…) in PAYMONGO_WEBHOOK_SECRET. The signature is always checked, and the
// payment is confirmed with PayMongo's API before the order is marked paid.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed'], 405);
load_project_env();
$secret = trim((string)env_value('PAYMONGO_WEBHOOK_SECRET'));
$body = (string)file_get_contents('php://input');
if ($secret === '' || !PayMongoService::enabled() || strlen($body) > 200000) {
    json_response(['error' => 'Webhook not configured'], 404);
}
$event = json_decode($body, true);
$attributes = is_array($event['data']['attributes'] ?? null) ? $event['data']['attributes'] : [];
$liveMode = ($attributes['livemode'] ?? false) === true;
if (!PayMongoService::verifySignature((string)($_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? ''), $body, $secret, $liveMode, time())) {
    json_response(['error' => 'Invalid signature'], 401);
}
// Only accept events for the mode of our key (a test event can never pay a live order).
if ($liveMode === PayMongoService::isTestMode()) {
    json_response(['ok' => true, 'ignored' => 'mode']);
}
if (($attributes['type'] ?? '') !== 'checkout_session.payment.paid') {
    json_response(['ok' => true, 'ignored' => 'event']);
}
try {
    $sessionId = (string)($attributes['data']['id'] ?? '');
    $service = new PayMongoService(db());
    // Trust PayMongo's API, not the event body, for whether and how much was paid.
    $service->recordPayment($service->fetchSession($sessionId));
    json_response(['ok' => true]);
} catch (InvalidArgumentException $e) {
    json_response(['ok' => true, 'ignored' => 'session']);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Could not record payment'], 500); // PayMongo retries
}
