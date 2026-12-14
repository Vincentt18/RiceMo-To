<?php
declare(strict_types=1);

/**
 * Printed kitchen ticket and order slip (GET /staff/print-order.php).
 */
final class OrderPrintTest extends ApiTestCase
{
    private const PAGE = '/staff/print-order.php';

    public function testKitchenTicketShowsWhatToCookWithoutPrices(): void
    {
        $kitchen = $this->signedIn('staff');
        $order = $this->placedOrder($kitchen, [['tapsilog-supreme', 2, ['Fried Egg']], ['chicken-inasal', 1]], ['customer_name' => '<b>Juan</b>', 'cash_received' => '1000', 'pos_cash' => true]);

        $response = $kitchen->get(self::PAGE . '?order=' . $order['order_number']);
        $this->assertStatus(200, $response);
        $html = $response->body;
        self::assertStringContainsString('Kitchen ticket', $html);
        self::assertStringContainsString($order['order_number'], $html);
        self::assertStringContainsString('PICKUP', $html);
        self::assertMatchesRegularExpression('/<b>2 ×<\/b> <span>Tapsilog Supreme<small>\+ Fried Egg<\/small>/u', $html);
        self::assertStringContainsString('<b>1 ×</b> <span>Chicken Inasal', $html);
        self::assertStringContainsString('&lt;b&gt;Juan&lt;/b&gt;', $html, 'Names are escaped');
        self::assertStringNotContainsString('<b>Juan</b>', $html);
        self::assertStringNotContainsString('₱', $html, 'The kitchen ticket has no prices');
    }

    public function testOrderSlipShowsTotalsCashAndChange(): void
    {
        $kitchen = $this->signedIn('staff');
        $order = $this->placedOrder($kitchen, [['tapsilog-supreme', 1]], ['cash_received' => '1000', 'pos_cash' => true]);
        $total = Money::toCents((string)$order['total']);

        $html = $kitchen->get(self::PAGE . '?copy=slip&cash=1000&order=' . strtolower($order['order_number']))->body;
        self::assertStringContainsString('ORDER SLIP – NOT AN OFFICIAL RECEIPT', $html);
        self::assertStringContainsString('₱' . Money::display((string)$order['total']), $html);
        self::assertMatchesRegularExpression('/<dt>Change<\/dt><dd>₱' . preg_quote(Money::displayCents(100000 - $total), '/') . '<\/dd>/u', $html);
        self::assertStringContainsString('Payment: Cash · paid', $html);

        // Without the cash amount (e.g. reprinted from the kitchen board) there is no change line.
        self::assertStringNotContainsString('<dt>Change</dt>', $kitchen->get(self::PAGE . '?copy=slip&order=' . $order['order_number'])->body);
    }

    public function testPaperWidthIsRememberedOnTheDevice(): void
    {
        $kitchen = $this->signedIn('staff');
        $order = $this->placedOrder($kitchen, [['tapsilog-supreme', 1]], ['cash_received' => '1000', 'pos_cash' => true]);
        $url = self::PAGE . '?order=' . $order['order_number'];

        self::assertStringContainsString('class="print-page paper-80"', $kitchen->get($url)->body, 'Default 80 mm');
        self::assertStringContainsString('class="print-page paper-58"', $kitchen->get($url . '&paper=58')->body);
        self::assertStringContainsString('class="print-page paper-58"', $kitchen->get($url)->body, 'Saved for the next ticket');
        self::assertStringContainsString('class="print-page paper-58"', $kitchen->get($url . '&paper=100')->body, 'An unknown width is ignored');
    }

    public function testUnknownOrdersAndCancelledOrders(): void
    {
        $kitchen = $this->signedIn('staff');
        foreach (['RM000000NOPE', "RM'; DROP", ''] as $number) {
            $response = $kitchen->get(self::PAGE . '?order=' . rawurlencode($number));
            $this->assertStatus(404, $response, $number);
            self::assertStringContainsString('Order not found', $response->body);
        }

        $order = $this->placedOrder($this->signedIn('customer'), [['tapsilog-supreme', 1]]);
        $this->assertStatus(200, $this->changeStatus($kitchen, $order, 'cancelled'));
        self::assertStringContainsString('CANCELLED', $kitchen->get(self::PAGE . '?order=' . $order['order_number'])->body);
    }
}
