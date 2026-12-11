<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// Delivery distance and fee for a map point, for the menu page's area check and the walk-in
// (POS) screen. Uses the same routing services and fallbacks as checkout (DeliveryService), so
// browsers never call the routing services directly. Public, so it is rate-limited per visitor.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => 'Method not allowed'], 405);
header('Cache-Control: no-store');
$pdo = db();
try {
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume('delivery-estimate', client_ip(), 20);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Delivery estimates are unavailable right now.'], 503);
}
if ($retryAfter !== null) {
    header('Retry-After: ' . $retryAfter);
    json_response(['error' => 'Too many checks. Please wait a moment and try again.'], 429);
}

$lat = filter_var($_GET['lat'] ?? null, FILTER_VALIDATE_FLOAT);
$lng = filter_var($_GET['lng'] ?? null, FILTER_VALIDATE_FLOAT);
if ($lat === false || $lng === false || abs($lat) > 90 || abs($lng) > 180) {
    json_response(['error' => 'Choose a valid location on the map.'], 422);
}

try {
    $quote = (new DeliveryService($pdo))->quote((float)$lat, (float)$lng);
    json_response([
        'ok' => true,
        'distance_km' => $quote['distance_km'],
        'duration_minutes' => $quote['duration_minutes'],
        'delivery_fee' => $quote['delivery_fee'],
        'distance_estimated' => $quote['distance_estimated'],
    ]);
} catch (InvalidArgumentException $e) {
    $maxKm = (float)$pdo->query('SELECT max_delivery_km FROM store_settings WHERE id=1')->fetchColumn();
    json_response(['error' => sprintf('This location is outside our %.1f km delivery area.', $maxKm), 'outside' => true], 422);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Delivery estimates are unavailable right now.'], 503);
}
