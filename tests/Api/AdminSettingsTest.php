<?php
declare(strict_types=1);

/**
 * Admin → Store settings (/admin/settings.php): store details, homepage favorites and promos.
 */
final class AdminSettingsTest extends ApiTestCase
{
    private const PAGE = '/admin/settings.php';

    /**
     * @param array<string, string> $changes
     * @return array<string, string> A valid store settings form.
     */
    private function storeForm(array $changes = []): array
    {
        return array_merge([
            'action' => 'save_store_settings',
            'address' => '12 Rizal St, Batangas City',
            'contact_phone' => '(043) 123-4567',
            'contact_email' => 'hello@example.test',
            'open_time' => '09:30',
            'close_time' => '21:00',
            'latitude' => '13.7565',
            'longitude' => '121.0583',
            'base_delivery_fee' => '45.50',
            'per_km_rate' => '10',
            'max_delivery_km' => '12.5',
            'is_open' => 'on',
        ], $changes);
    }

    /**
     * @param array<string, string> $changes
     * @return array<string, string> A valid new-promo form.
     */
    private function promoForm(array $changes = []): array
    {
        return array_merge([
            'action' => 'save_promo',
            'code' => 'summer-25',
            'discount_type' => 'percent',
            'discount_value' => '25',
            'minimum_order' => '150',
            'max_uses' => '50',
            'max_uses_per_user' => '2',
            'starts_at' => '2026-03-01T08:00',
            'ends_at' => '2026-03-31T22:00',
            'promo_active' => 'on',
        ], $changes);
    }

    public function testSavesStoreSettings(): void
    {
        $admin = $this->signedIn('admin');
        $this->assertSaved('Store settings updated.', $admin->postForm(self::PAGE, $this->storeForm()));

        $row = $this->env->db->query('SELECT * FROM store_settings WHERE id=1')->fetch();
        self::assertSame('1', (string)$row['is_open']);
        self::assertSame('12 Rizal St, Batangas City', $row['address']);
        self::assertSame('(043) 123-4567', $row['contact_phone']);
        self::assertSame('hello@example.test', $row['contact_email']);
        self::assertSame('09:30:00', $row['open_time']);
        self::assertSame('21:00:00', $row['close_time']);
        self::assertSame('13.7565000', $row['latitude']);
        self::assertSame('45.50', $row['base_delivery_fee']);
        self::assertSame('10.00', $row['per_km_rate']);
        self::assertSame('12.50', $row['max_delivery_km']);
        self::assertNotSame('', $row['business_hours']);
        self::assertSame(1, $this->rowCount('activity_logs', "action='store_settings_updated'"));

        // An unticked switch closes the store.
        $form = $this->storeForm();
        unset($form['is_open']);
        $this->assertSaved('Store settings updated.', $admin->postForm(self::PAGE, $form));
        self::assertSame('0', (string)$this->value('SELECT is_open FROM store_settings WHERE id=1'));
    }

    public function testRejectsInvalidStoreSettings(): void
    {
        $admin = $this->signedIn('admin');
        $before = $this->env->db->query('SELECT * FROM store_settings WHERE id=1')->fetch();
        $cases = [
            'address' => [['address' => ''], 'Check your address'],
            'latitude' => [['latitude' => '91'], 'Check your address'],
            'longitude' => [['longitude' => 'east'], 'Check your address'],
            'negative fee' => [['base_delivery_fee' => '-1'], 'Check your address'],
            'zero distance' => [['max_delivery_km' => '0'], 'Check your address'],
            'fee too high' => [['per_km_rate' => '10000.01'], 'at most ₱10,000'],
            'too far' => [['max_delivery_km' => '501'], 'at most 500 km'],
            'phone letters' => [['contact_phone' => 'call me'], 'Check the phone and email'],
            'phone no digits' => [['contact_phone' => '()-'], 'Check the phone and email'],
            'email' => [['contact_email' => 'not-an-email'], 'Check the phone and email'],
            'opening time' => [['open_time' => '25:00'], 'valid opening and closing times'],
        ];
        foreach ($cases as $case => [$changes, $message]) {
            $this->assertRejected($message, $admin->postForm(self::PAGE, $this->storeForm($changes)));
            self::assertEquals($before, $this->env->db->query('SELECT * FROM store_settings WHERE id=1')->fetch(), "Nothing saved for: {$case}");
        }
        self::assertSame(0, $this->rowCount('activity_logs', "action='store_settings_updated'"));
    }

    public function testChoosesUpToThreeFanFavorites(): void
    {
        $admin = $this->signedIn('admin');
        $ids = array_map('intval', $this->env->db->query('SELECT id FROM menu_items ORDER BY id LIMIT 4')->fetchAll(PDO::FETCH_COLUMN));

        $this->assertSaved('Homepage fan favorites updated.', $admin->postForm(self::PAGE, ['action' => 'save_fan_favorites', 'fan_favorites' => [$ids[0], $ids[1], $ids[1]]]));
        self::assertSame([$ids[0], $ids[1]], $this->featured());

        $this->assertRejected('no more than three', $admin->postForm(self::PAGE, ['action' => 'save_fan_favorites', 'fan_favorites' => $ids]));
        $this->assertRejected('no longer exist', $admin->postForm(self::PAGE, ['action' => 'save_fan_favorites', 'fan_favorites' => [$ids[2], 999999]]));
        $this->assertRejected('valid menu items', $admin->postForm(self::PAGE, ['action' => 'save_fan_favorites', 'fan_favorites' => ['abc']]));
        self::assertSame([$ids[0], $ids[1]], $this->featured(), 'Refused changes keep the old favorites');

        // Sending none clears them.
        $this->assertSaved('Homepage fan favorites updated.', $admin->postForm(self::PAGE, ['action' => 'save_fan_favorites']));
        self::assertSame([], $this->featured());
        self::assertSame(2, $this->rowCount('activity_logs', "action='fan_favorites_updated'"));
    }

    public function testCreatesPromo(): void
    {
        $admin = $this->signedIn('admin');
        $this->assertSaved('Promo created.', $admin->postForm(self::PAGE, $this->promoForm()));

        $promo = $this->promo('SUMMER-25');
        self::assertSame('percent', $promo['discount_type']);
        self::assertSame('25.00', $promo['discount_value']);
        self::assertSame('150.00', $promo['minimum_order']);
        self::assertSame('50', (string)$promo['max_uses']);
        self::assertSame('2', (string)$promo['max_uses_per_user']);
        self::assertSame('1', (string)$promo['active']);
        self::assertSame('2026-03-01 08:00:00', $promo['starts_at']);
        self::assertSame('2026-03-31 22:00:00', $promo['ends_at']);
        self::assertSame(1, $this->rowCount('activity_logs', "action='promo_created' AND entity_id=?", [$promo['id']]));

        // Inactive and with no dates.
        $form = $this->promoForm(['code' => 'FLAT20', 'discount_type' => 'fixed', 'discount_value' => '20', 'starts_at' => '', 'ends_at' => '']);
        unset($form['promo_active']);
        $this->assertSaved('Promo created.', $admin->postForm(self::PAGE, $form));
        $flat = $this->promo('FLAT20');
        self::assertSame('0', (string)$flat['active']);
        self::assertNull($flat['starts_at']);
        self::assertNull($flat['ends_at']);
    }

    public function testRejectsInvalidPromos(): void
    {
        $admin = $this->signedIn('admin');
        $promos = $this->rowCount('promos');
        $cases = [
            'existing code' => [['code' => 'rice10'], 'already exists'],
            'bad characters' => [['code' => 'RICE 10'], 'only letters, numbers'],
            'empty code' => [['code' => ''], 'only letters, numbers'],
            'over 100%' => [['discount_value' => '100.01'], 'cannot exceed 100%'],
            'zero discount' => [['discount_value' => '0'], 'valid discount'],
            'unknown type' => [['discount_type' => 'bogo'], 'valid discount'],
            'negative minimum' => [['minimum_order' => '-5'], 'valid discount'],
            'huge discount' => [['discount_type' => 'fixed', 'discount_value' => '100000.01'], 'at most ₱100,000'],
            'per user above total' => [['max_uses' => '2', 'max_uses_per_user' => '3'], 'valid usage limits'],
            'zero uses' => [['max_uses' => '0'], 'valid usage limits'],
            'bad date' => [['starts_at' => '2026-02-30T08:00'], 'valid promo start and end'],
            'end before start' => [['starts_at' => '2026-03-02T08:00', 'ends_at' => '2026-03-01T08:00'], 'end time must be after'],
        ];
        foreach ($cases as $case => [$changes, $message]) {
            $this->assertRejected($message, $admin->postForm(self::PAGE, $this->promoForm($changes)));
            self::assertSame($promos, $this->rowCount('promos'), "No promo saved for: {$case}");
        }
    }

    public function testTurnsPromoOffAndOnAndDeletesIt(): void
    {
        $admin = $this->signedIn('admin');
        $id = (int)$this->promo('RICE10')['id'];

        $this->assertSaved('Promo deactivated.', $admin->postForm(self::PAGE, ['action' => 'toggle_promo', 'promo_id' => $id, 'active' => '0']));
        self::assertSame('0', (string)$this->promo('RICE10')['active']);
        $this->assertSaved('Promo activated.', $admin->postForm(self::PAGE, ['action' => 'toggle_promo', 'promo_id' => $id, 'active' => '1']));
        self::assertSame('1', (string)$this->promo('RICE10')['active']);
        $this->assertRejected('valid promo status', $admin->postForm(self::PAGE, ['action' => 'toggle_promo', 'promo_id' => $id, 'active' => '2']));
        $this->assertRejected('Promo not found', $admin->postForm(self::PAGE, ['action' => 'toggle_promo', 'promo_id' => 999999, 'active' => '1']));

        $this->assertSaved('Promo deleted.', $admin->postForm(self::PAGE, ['action' => 'delete_promo', 'promo_id' => $id]));
        self::assertSame(0, $this->rowCount('promos', 'id=?', [$id]));
        $this->assertRejected('Promo not found', $admin->postForm(self::PAGE, ['action' => 'delete_promo', 'promo_id' => $id]));
        self::assertSame(1, $this->rowCount('activity_logs', "action='promo_deleted' AND entity_id=?", [$id]));
    }

    public function testRefusesUnknownActionAndMissingToken(): void
    {
        $admin = $this->signedIn('admin');
        $this->assertRejected('valid settings action', $admin->postForm(self::PAGE, ['action' => 'drop_tables']));

        $before = $this->env->db->query('SELECT * FROM store_settings WHERE id=1')->fetch();
        $response = $admin->postForm(self::PAGE, $this->storeForm(), withToken: false);
        self::assertNotSame('Store settings updated.', $response->flash());
        self::assertEquals($before, $this->env->db->query('SELECT * FROM store_settings WHERE id=1')->fetch());
    }

    public function testAuditLogDescribesActivity(): void
    {
        $admin = $this->signedIn('admin');
        $this->assertSaved('Promo created.', $admin->postForm(self::PAGE, $this->promoForm()));
        $page = $admin->get(self::PAGE);
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Admin 1 created promo #', $page->body);
        self::assertStringContainsString('<option value="promo_created">Promo created</option>', $page->body);
    }

    public function testListsPromosWithUsesAndTheMenuForFavorites(): void
    {
        $admin = $this->signedIn('admin');
        $insert = $this->env->db->prepare("INSERT INTO promos (code,discount_type,discount_value,max_uses,active) VALUES (?,'fixed',20,100,?)");
        foreach ([['ZETA', 1], ['ALPHA', 0], ['BETA', 1]] as [$code, $active]) {
            $insert->execute([$code, $active]);
        }
        $order = $this->env->db->prepare("INSERT INTO orders (order_number,order_type,status,subtotal,total,customer_name,customer_phone,promo_code) VALUES (?,'takeout',?,100,80,'Juan',?,'BETA')");
        foreach ([['RM-B1', 'completed'], ['RM-B2', 'pending'], ['RM-B3', 'cancelled']] as [$number, $status]) {
            $order->execute([$number, $status, self::PHONE]);
        }
        $this->env->db->exec("UPDATE menu_items SET is_featured=1");

        $page = $admin->get(self::PAGE);
        $this->assertStatus(200, $page);
        preg_match_all('/<td data-label="Code"><b>(.*?)<\/b><\/td>/', $page->body, $codes);
        self::assertSame(['BETA', 'RICE10', 'ZETA', 'ALPHA'], $codes[1], 'Active promos first (RICE10 is seeded), then by code');
        self::assertMatchesRegularExpression('/<b>BETA<\/b>.*?<td data-label="Usage">2 \/ 100 total/s', $page->body, 'Cancelled orders do not count as uses');
        self::assertMatchesRegularExpression('/<b>ZETA<\/b>.*?<td data-label="Usage">0 \/ 100 total/s', $page->body);

        preg_match_all('/name="fan_favorites\[\]" value="(\d+)" checked/', $page->body, $favorites);
        self::assertNotEmpty($favorites[1]);
        self::assertSame($this->featured(), $this->sortedInts($favorites[1]), 'Every menu item is listed, featured ones ticked');
        self::assertStringContainsString('More than three items are currently featured', $page->body);
        $address = htmlspecialchars((string)$this->value('SELECT address FROM store_settings WHERE id=1'), ENT_QUOTES, 'UTF-8');
        self::assertStringContainsString('name="address" value="' . $address . '"', $page->body);
    }

    /**
     * @param list<string> $values
     * @return list<int>
     */
    private function sortedInts(array $values): array
    {
        $ints = array_map('intval', $values);
        sort($ints);
        return $ints;
    }

    /** @return list<int> */
    private function featured(): array
    {
        return array_map('intval', $this->env->db->query('SELECT id FROM menu_items WHERE is_featured=1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<string, mixed> */
    private function promo(string $code): array
    {
        $stmt = $this->env->db->prepare('SELECT * FROM promos WHERE code=?');
        $stmt->execute([$code]);
        $promo = $stmt->fetch();
        self::assertIsArray($promo, "Promo {$code} is missing");
        return $promo;
    }
}
