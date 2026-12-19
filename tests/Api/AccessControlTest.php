<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

/** Who may use what: every protected API and page, signed out and in each role. */
final class AccessControlTest extends ApiTestCase
{
    private const ROLES = ['customer', 'staff', 'rider', 'admin'];

    /** API endpoint => roles allowed. Every other role must get 403, and a signed-out visitor 401. */
    private const API = [
        'POST /api/admin/menu-suggest.php' => ['admin'],
        'GET /api/admin/notifications.php' => ['staff', 'admin'],
        'POST /api/checkout/quote.php' => ['customer'],
        'GET /api/deliveries/availability.php' => ['rider'],
        'POST /api/deliveries/complete.php' => ['rider'],
        'GET /api/deliveries/history.php' => ['rider'],
        'POST /api/deliveries/remit.php' => ['admin'],
        'POST /api/inventory/adjust.php' => ['admin'],
        'GET /api/kitchen/sold-out.php' => ['staff', 'admin'], // POST: KitchenSoldOutTest
        'POST /api/kitchen/print-claim.php' => ['staff', 'admin'],
        'POST /api/orders/cancel.php' => ['customer'],
        'POST /api/orders/create.php' => ['customer', 'staff', 'admin'],
        'GET /api/orders/list.php' => ['customer', 'staff', 'admin', 'rider'],
        'POST /api/orders/rate.php' => ['customer'],
        'POST /api/orders/reorder.php' => ['customer'],
        'POST /api/orders/update-status.php' => ['staff', 'admin'],
        'POST /api/payments/pay.php' => ['customer'],
        'POST /api/payments/refund.php' => ['admin'],
        'POST /api/payments/status.php' => ['customer'],
        'GET /api/staff/shift.php' => ['staff', 'rider'],
        'GET /api/tables/bills.php' => ['staff', 'admin'],
        'POST /api/tables/settle.php' => ['staff', 'admin'],
    ];

    /** Page => roles allowed. Others get a 403 page; a signed-out visitor is sent to the login page. */
    private const PAGES = [
        '/admin/dashboard.php' => ['admin'], '/admin/delivery-proof.php' => ['admin'], '/admin/inventory.php' => ['admin'],
        '/admin/menu.php' => ['admin'], '/admin/reports.php' => ['admin'], '/admin/settings.php' => ['admin'],
        '/admin/staff.php' => ['admin'], '/admin/users.php' => ['admin'], '/admin/tables.php' => ['admin'], '/admin/table-qr.php' => ['admin'],
        '/staff/kitchen-board.php' => ['staff', 'admin'], '/staff/pos.php' => ['staff', 'admin'], '/staff/print-order.php' => ['staff', 'admin'],
        '/staff/print-bill.php' => ['staff', 'admin'],
        '/rider/deliveries.php' => ['rider'],
        '/customer/checkout.php' => ['customer'], '/customer/orders.php' => ['customer'],
    ];

    /** @return iterable<string, array{string}> */
    public static function roles(): iterable
    {
        foreach (self::ROLES as $role) {
            yield $role => [$role];
        }
    }

    public function testEveryEndpointAndPageListedHere(): void
    {
        $root = dirname(__DIR__, 2) . '/public';
        $protected = [];
        foreach ([...glob($root . '/api/*/*.php'), ...glob($root . '/api/*.php'), ...glob($root . '/{admin,staff,rider,customer}/*.php', GLOB_BRACE)] as $file) {
            if (preg_match('/\b(?:require_(?:api_)?role|api_post_endpoint)\(/', (string)file_get_contents($file)) === 1) {
                $protected[] = substr($file, strlen($root));
            }
        }
        $listed = [...array_map(static fn (string $key): string => explode(' ', $key)[1], array_keys(self::API)), ...array_keys(self::PAGES)];
        $listed[] = '/api/deliveries/proof.php'; // a photo, checked in testDeliveryProofPhotosArePrivate
        sort($protected);
        sort($listed);
        self::assertSame($protected, $listed, 'A protected endpoint or page was added or removed: list it in AccessControlTest with the roles that may use it.');
    }

    public function testSignedOutVisitorsAreKeptOut(): void
    {
        $visitor = $this->anonymous();
        $failures = [];
        foreach (array_keys(self::API) as $endpoint) {
            $status = $this->call($visitor, $endpoint)->status;
            if ($status !== 401) {
                $failures[] = "{$endpoint}: HTTP {$status}, expected 401";
            }
        }
        foreach (array_keys(self::PAGES) as $page) {
            $response = $visitor->get($page);
            if ($response->status !== 302 || $response->header('location') !== '/login.php') {
                $failures[] = "{$page}: HTTP {$response->status} to '{$response->header('location')}', expected a redirect to /login.php";
            }
        }
        self::assertSame([], $failures);
    }

    #[DataProvider('roles')]
    public function testEachRoleIsRefusedWhatIsNotTheirs(string $role): void
    {
        $browser = $this->signedIn($role);
        $failures = [];
        foreach (self::API as $endpoint => $allowed) {
            $status = $this->call($browser, $endpoint)->status;
            if (!in_array($role, $allowed, true) && $status !== 403) {
                $failures[] = "{$endpoint}: HTTP {$status}, expected 403";
            }
            if (in_array($role, $allowed, true) && (in_array($status, [401, 403], true) || $status >= 500)) {
                $failures[] = "{$endpoint}: HTTP {$status}, but {$role} is allowed";
            }
        }
        foreach (self::PAGES as $page => $allowed) {
            $response = $browser->get($page);
            if (!in_array($role, $allowed, true) && $response->status !== 403) {
                $failures[] = "{$page}: HTTP {$response->status}, expected 403";
            }
            // Allowed: anything but a refusal or a crash (e.g. 400 for a page opened without its order).
            if (in_array($role, $allowed, true) && (in_array($response->status, [401, 403], true) || $response->status >= 500 || $response->header("location") === "/login.php")) {
                $failures[] = "{$page}: HTTP {$response->status}, but {$role} is allowed";
            }
        }
        self::assertSame([], $failures, "Signed in as {$role}");
    }

    public function testChangesNeedTheFormToken(): void
    {
        $customer = $this->signedIn('customer');
        $body = ['items' => [['id' => $this->itemId('chicken-inasal'), 'quantity' => 1]], 'order_type' => 'takeout', 'payment_method' => 'cod',
            'customer_name' => 'Juan', 'customer_phone' => self::PHONE, 'accept_legal' => true];

        $this->assertStatus(419, $customer->postJson('/api/orders/create.php', $body, withToken: false));
        $this->assertStatus(419, $customer->request('POST', '/api/orders/create.php', (string)json_encode($body), ['Content-Type: application/json', 'X-CSRF-Token: ' . str_repeat('0', 64)]));
        self::assertSame(0, $this->rowCount('orders'));
    }

    public function testCustomersSeeOnlyTheirOwnOrders(): void
    {
        $alice = $this->signedIn('customer');
        $bob = $this->signedIn('customer');
        $aliceOrder = $this->placedOrder($alice, [['chicken-inasal', 1]]);
        $bobOrder = $this->placedOrder($bob, [['bicol-express', 1]]);

        self::assertSame([$aliceOrder['order_number']], array_column($alice->get('/api/orders/list.php')->json()['orders'], 'order_number'));
        self::assertSame([$bobOrder['order_number']], array_column($bob->get('/api/orders/list.php')->json()['orders'], 'order_number'));
        $kitchenSees = array_column($this->signedIn('staff')->get('/api/orders/list.php')->json()['orders'], 'order_number');
        sort($kitchenSees);
        $all = [$aliceOrder['order_number'], $bobOrder['order_number']];
        sort($all);
        self::assertSame($all, $kitchenSees);
    }

    public function testRidersSeeOnlyDeliveriesAssignedToThem(): void
    {
        $riderA = $this->createUser('rider');
        $riderB = $this->createUser('rider');
        $insert = $this->env->db->prepare("INSERT INTO orders (order_number,order_type,status,rider_id,subtotal,total,customer_name,customer_phone,delivery_address)
            VALUES (?, 'delivery', ?, ?, 100, 100, 'Customer', '09171234567', 'Somewhere')");
        $insert->execute(['RMTESTA1', 'out_for_delivery', $riderA['id']]);
        $insert->execute(['RMTESTB1', 'out_for_delivery', $riderB['id']]);
        $insert->execute(['RMTESTA2', 'completed', $riderA['id']]);

        $browser = $this->anonymous();
        $browser->signIn($riderA['email'], self::PASSWORD);
        self::assertSame(['RMTESTA1'], array_column($browser->get('/api/orders/list.php')->json()['orders'], 'order_number'));
    }

    public function testDeliveryProofPhotosArePrivate(): void
    {
        $this->assertStatus(302, $this->anonymous()->get('/api/deliveries/proof.php?order_id=1'));
        $this->assertStatus(403, $this->signedIn('customer')->get('/api/deliveries/proof.php?order_id=1'));
        $this->assertStatus(403, $this->signedIn('staff')->get('/api/deliveries/proof.php?order_id=1'));
    }

    public function testDeactivatedAccountLosesAccessAtOnce(): void
    {
        $customer = $this->signedIn('customer');
        $this->assertStatus(200, $customer->get('/api/orders/list.php'));

        $this->env->db->exec("UPDATE users SET is_active=0 WHERE role='customer'");
        $this->assertStatus(401, $customer->get('/api/orders/list.php'));
    }

    public function testPasswordChangeSignsOutOtherSessions(): void
    {
        $customer = $this->signedIn('customer');
        $this->env->db->exec("UPDATE users SET auth_version=auth_version+1 WHERE role='customer'");
        $this->assertStatus(401, $customer->get('/api/orders/list.php'));
    }

    public function testTemporaryPasswordMustBeReplacedFirst(): void
    {
        $staff = $this->signedIn('staff', ['must_change_password' => 1]);

        $response = $staff->get('/api/orders/list.php');
        $this->assertStatus(403, $response);
        self::assertTrue($response->json()['password_change_required'] ?? false);
        self::assertSame('/profile.php?welcome=1', $staff->get('/staff/kitchen-board.php')->header('location'));
    }

    public function testWrongPasswordDoesNotSignIn(): void
    {
        $user = $this->createUser('admin');
        $this->expectExceptionMessage('did not match');
        $this->anonymous()->signIn($user['email'], 'not-the-password');
    }

    public function testUnverifiedEmailCannotSignIn(): void
    {
        $user = $this->createUser('customer', ['email_verified_at' => null]);
        $this->expectExceptionMessage('verify your email');
        $this->anonymous()->signIn($user['email'], self::PASSWORD);
    }

    private function call(Browser $browser, string $endpoint): HttpResponse
    {
        [$method, $path] = explode(' ', $endpoint, 2);
        return $method === 'GET' ? $browser->get($path) : $browser->postJson($path, []);
    }
}
