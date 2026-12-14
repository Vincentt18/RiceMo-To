<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\order_print_test.php
// Printed kitchen tickets and order slips: option labels, payment line, cash and change, paper width.
require_once __DIR__ . '/../src/services/Money.php';
require_once __DIR__ . '/../src/services/PayMongoService.php';
require_once __DIR__ . '/../src/services/OrderPrintService.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

// Options saved with an order item
$assertSame(['Extra egg', 'Extra hot'], OrderPrintService::optionLabels('[{"addon_id":1,"name":"Extra egg","price":"15.00"},{"spice":"extra-hot"}]'), 'Add-on and spice');
$assertSame(['Mild'], OrderPrintService::optionLabels('[{"spice":"mild"}]'), 'Mild');
foreach ([null, '', 'not json', '{"name":"x"}', '[1,"a",null]', '[{"name":""}]'] as $bad) {
    $assertSame([], OrderPrintService::optionLabels($bad), 'Nothing usable: ' . var_export($bad, true));
}

// Order types and payment
$assertSame('Pickup', OrderPrintService::orderTypeLabel('takeout'), 'Pickup');
$assertSame('Dine-in', OrderPrintService::orderTypeLabel('dine_in'), 'Dine-in on the slip');
$assertSame('Walk-in', OrderPrintService::orderTypeLabel('dine_in', true), 'Walk-in on the kitchen ticket, as on the board');
$assertSame('Cash · paid', OrderPrintService::paymentLabel(['payment_method' => 'cod', 'order_type' => 'takeout', 'payment_status' => 'paid', 'paid_via' => null]), 'Counter cash');
$assertSame('Cash on delivery · unpaid', OrderPrintService::paymentLabel(['payment_method' => 'cod', 'order_type' => 'delivery', 'payment_status' => 'unpaid', 'paid_via' => null]), 'COD');
$assertSame('Online · unpaid', OrderPrintService::paymentLabel(['payment_method' => 'online', 'order_type' => 'delivery', 'payment_status' => 'unpaid', 'paid_via' => null]), 'Online, not paid yet');

// Cash handed over and change
$assertSame(['cash' => '500.00', 'change' => '151.00'], OrderPrintService::cashAndChange('349.00', '500'), 'Change');
$assertSame(['cash' => '349.00', 'change' => '0.00'], OrderPrintService::cashAndChange('349.00', '349.00'), 'Exact cash');
foreach ([null, '', '100', 'abc', '-500', '1e3', '500.001', '9999999999999', 500] as $bad) {
    $assertSame(null, OrderPrintService::cashAndChange('349.00', $bad), 'No cash line: ' . var_export($bad, true));
}

// Paper width: the request, then the device's saved choice, then 80 mm
$assertSame('58', OrderPrintService::paperWidth('58', '80'), 'Requested');
$assertSame('58', OrderPrintService::paperWidth(null, '58'), 'Saved');
$assertSame('80', OrderPrintService::paperWidth('100', 'x'), 'Default');
$assertSame('80', OrderPrintService::paperWidth(['58'], null), 'Array from the query string');

echo "Order print tests passed.\n";
