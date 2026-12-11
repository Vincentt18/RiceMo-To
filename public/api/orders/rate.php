<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POST {"order_number":"RM-…","rating":1-5,"comment":"optional"}
// Rate a completed order, or change the rating, up to 14 days after it was completed.
$user = require_api_role(['customer']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed'], 405);
verify_csrf();
$data = read_json();
try {
    $saved = (new OrderRatingService(db()))->rate((int)$user['id'], (string)($data['order_number'] ?? ''), $data['rating'] ?? null, $data['comment'] ?? null, new DateTimeImmutable());
    json_response(['ok' => true] + $saved);
} catch (InvalidArgumentException | DomainException $e) {
    json_response(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Your rating could not be saved right now. Please try again.'], 500);
}
