<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// Kitchen board auto-print (OrderPrintService::claimKitchenTicket).
//   POST {"order_id"}:                  {"claimed": true, "order_number"} when this device should print it
//   POST {"order_id", "release": true}: printing failed; give the ticket back so it is tried again
$user = api_post_endpoint(['staff', 'admin']);
$data = read_json();
$orderId = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT);

api_respond(static function () use ($orderId, $data): array {
    if ($orderId === false || $orderId < 1) {
        throw new InvalidArgumentException('Choose an order');
    }
    $service = new OrderPrintService(db());
    if (($data['release'] ?? false) === true) {
        $service->releaseKitchenTicket($orderId);
        return ['ok' => true];
    }
    $number = $service->claimKitchenTicket($orderId);
    return $number === null ? ['claimed' => false] : ['claimed' => true, 'order_number' => $number];
}, 'Could not claim the ticket');
