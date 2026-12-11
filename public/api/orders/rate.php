<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POST {"order_number":"RM-…","rating":1-5,"comment":"optional"}
// Rate a completed order, or change the rating, up to 14 days after it was completed.
$user = api_post_endpoint(['customer']);
$data = read_json();
api_respond(
    static fn (): array => ['ok' => true] + (new OrderRatingService(db()))->rate((int)$user['id'], (string)($data['order_number'] ?? ''), $data['rating'] ?? null, $data['comment'] ?? null, new DateTimeImmutable()),
    'Your rating could not be saved right now. Please try again.'
);
