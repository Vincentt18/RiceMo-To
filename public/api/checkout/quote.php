<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

$user = require_api_role(['customer']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'Method not allowed'], 405);
}
verify_csrf();
$pdo = db();
try {
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume(
        'checkout-quote',
        client_ip(),
        20
    );
    if ($retryAfter !== null) {
        header('Retry-After: ' . $retryAfter);
        json_response(['error' => 'Too many quote requests. Please wait a moment and try again.'], 429);
    }
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Unable to calculate this checkout estimate right now'], 503);
}
$data = read_json();
$quoteService = new CheckoutQuoteService($pdo);

try {
    $preparedDelivery = $quoteService->prepareDelivery($data, false);
    $pdo->beginTransaction();
    $quote = $quoteService->quote($data, $preparedDelivery, (int)$user['id']);
    $pdo->commit();
    json_response(['ok' => true, 'quote' => $quote], 200);
} catch (InvalidArgumentException|DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    report_error($e);
    $message = $e instanceof PDOException
        ? 'Unable to calculate this checkout estimate right now'
        : $e->getMessage();
    json_response(['error' => $message], 503);
}
