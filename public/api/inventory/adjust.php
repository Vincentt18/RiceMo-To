<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POST {"ingredient_id","action":"stock_in"|"wastage","quantity","note"?} (InventoryService::adjust).
$user = api_post_endpoint(['admin']);
$data = read_json();
$quantity = filter_var($data['quantity'] ?? null, FILTER_VALIDATE_FLOAT);

api_respond(static fn (): array => [
    'ok' => true,
    'quantity' => (new InventoryService(db()))->adjust(
        (int)$user['id'],
        (int)filter_var($data['ingredient_id'] ?? null, FILTER_VALIDATE_INT),
        (string)($data['action'] ?? ''),
        $quantity === false ? NAN : $quantity,
        (string)($data['note'] ?? '')
    ),
], 'Inventory update failed');
