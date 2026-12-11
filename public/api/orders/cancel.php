<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POST {"order_number"}: a customer cancels their own pending order (OrderService::cancelByCustomer).
$user = api_post_endpoint(['customer']);
$data = read_json();
$orderNumber = trim((string)($data['order_number'] ?? ''));
if ($orderNumber === '' || strlen($orderNumber) > 24) {
    json_response(['error' => 'Choose an order to cancel.'], 400);
}

api_respond(
    static fn (): array => ['ok' => true] + (new OrderService(db()))->cancelByCustomer((int)$user['id'], $orderNumber),
    'Unable to cancel this order right now. Please try again.'
);
