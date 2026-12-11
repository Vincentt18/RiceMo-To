<?php
declare(strict_types=1);

/**
 * Admin → Team & accounts (/admin/users.php): changing an account's role and access, and the
 * searchable, paged account list. New team accounts and password resets: team_account_test.php.
 */
final class AdminUsersTest extends ApiTestCase
{
    private const PAGE = '/admin/users.php';

    public function testChangesRoleAndAccessAndSignsTheAccountOut(): void
    {
        $admin = $this->signedIn('admin', ['email' => 'owner@example.test']);
        $member = $this->createUser('customer', ['email' => 'ana@example.test']);
        $memberBrowser = $this->anonymous();
        $memberBrowser->signIn('ana@example.test', self::PASSWORD);
        $version = (int)$this->value('SELECT auth_version FROM users WHERE id=?', [$member['id']]);

        $this->assertSaved('Account updated.', $admin->postForm(self::PAGE, ['id' => (string)$member['id'], 'role' => 'staff', 'is_active' => 'on']));
        self::assertSame(['staff', 1, $version + 1], $this->account($member['id']));
        self::assertStringContainsString('login.php', $memberBrowser->get('/profile.php')->header('location'), 'A changed account is signed out everywhere');

        $this->assertSaved('Account updated.', $admin->postForm(self::PAGE, ['id' => (string)$member['id'], 'role' => 'staff']));
        self::assertSame(['staff', 0, $version + 2], $this->account($member['id']), 'No is_active box: deactivated');

        $logs = $this->env->db->prepare("SELECT user_id, details_json FROM activity_logs WHERE action='user_updated' AND entity_type='user' AND entity_id=? ORDER BY id");
        $logs->execute([$member['id']]);
        $rows = $logs->fetchAll();
        self::assertCount(2, $rows);
        self::assertSame($this->userId('owner@example.test'), (int)$rows[0]['user_id']);
        self::assertSame(['role' => 'staff', 'active' => '1'], json_decode($rows[0]['details_json'], true));
        self::assertSame(['role' => 'staff', 'active' => '0'], json_decode($rows[1]['details_json'], true));
    }

    public function testRefusesUnsafeChanges(): void
    {
        $admin = $this->signedIn('admin', ['email' => 'owner@example.test']);
        $self = $this->userId('owner@example.test');
        $rider = $this->createUser('rider');
        $customer = $this->createUser('customer');

        $this->assertRejected('cannot remove your own administrator access', $admin->postForm(self::PAGE, ['id' => (string)$self, 'role' => 'staff', 'is_active' => 'on']));
        $this->assertRejected('cannot remove your own administrator access', $admin->postForm(self::PAGE, ['id' => (string)$self, 'role' => 'admin']));
        $this->assertRejected('Select a valid account and role', $admin->postForm(self::PAGE, ['id' => (string)$customer['id'], 'role' => 'owner', 'is_active' => 'on']));
        $this->assertRejected('Select a valid account and role', $admin->postForm(self::PAGE, ['id' => 'x', 'role' => 'staff']));
        $this->assertRejected('Account not found', $admin->postForm(self::PAGE, ['id' => '999999', 'role' => 'staff', 'is_active' => 'on']));

        // A rider out on deliveries keeps the role until those orders are handed over.
        foreach (['RM-OUT-1', 'RM-OUT-2'] as $number) {
            $this->env->db->prepare("INSERT INTO orders (order_number,order_type,status,rider_id,subtotal,total,customer_name,customer_phone) VALUES (?,'delivery','out_for_delivery',?,100,100,'Juan',?)")
                ->execute([$number, $rider['id'], self::PHONE]);
        }
        $this->assertRejected('This rider is carrying 2 deliveries. Reassign them', $admin->postForm(self::PAGE, ['id' => (string)$rider['id'], 'role' => 'rider']));
        $this->assertRejected('This rider is carrying 2 deliveries', $admin->postForm(self::PAGE, ['id' => (string)$rider['id'], 'role' => 'staff', 'is_active' => 'on']));
        $this->env->db->exec("UPDATE orders SET status='completed' WHERE order_number='RM-OUT-2'");
        $this->assertRejected('This rider is carrying 1 delivery. Reassign it', $admin->postForm(self::PAGE, ['id' => (string)$rider['id'], 'role' => 'rider']));

        self::assertSame(['admin', 1], array_slice($this->account($self), 0, 2));
        self::assertSame(['rider', 1], array_slice($this->account($rider['id']), 0, 2));
        self::assertSame(0, $this->rowCount('activity_logs', "action='user_updated'"));
    }

    public function testListsTeamFirstWithSearchFilterAndPages(): void
    {
        $admin = $this->signedIn('admin', ['name' => 'Owner Olive', 'email' => 'owner@example.test']);
        $this->createUser('rider', ['name' => 'Rider Rico', 'email' => 'rico@example.test']);
        $this->createUser('staff', ['name' => 'Staff Sam', 'email' => 'sam@example.test', 'phone' => '09998887777']);
        for ($i = 1; $i <= 50; $i++) {
            $this->createUser('customer', ['name' => sprintf('Customer %02d', $i)]);
        }
        $this->createUser('customer', ['name' => '100% Real_Name']);

        $first = $admin->get(self::PAGE);
        $this->assertStatus(200, $first);
        self::assertSame(['Owner Olive', 'Staff Sam', 'Rider Rico'], array_slice($this->names($first->body), 0, 3), 'Admins, staff, riders, then customers');
        self::assertCount(50, $this->names($first->body));
        self::assertStringContainsString('Accounts <span>54</span>', $first->body);
        self::assertStringContainsString('Page 1 of 2 · showing 1–50 of 54', $first->body);
        self::assertStringContainsString('href="/admin/users.php?page=2"', $first->body);

        $second = $admin->get(self::PAGE . '?page=2');
        self::assertSame(['Customer 47', 'Customer 48', 'Customer 49', 'Customer 50'], $this->names($second->body));
        self::assertSame($this->names($second->body), $this->names($admin->get(self::PAGE . '?page=99')->body), 'Past the end: the last page');

        self::assertSame(['Staff Sam'], $this->names($admin->get(self::PAGE . '?q=8887')->body), 'Search covers phone');
        self::assertSame(['Rider Rico'], $this->names($admin->get(self::PAGE . '?q=RICO%40example')->body), 'Search covers email');
        self::assertSame(['100% Real_Name'], $this->names($admin->get(self::PAGE . '?q=' . rawurlencode('0% R'))->body), '% and _ are matched literally');
        self::assertSame(['Rider Rico'], $this->names($admin->get(self::PAGE . '?role=rider')->body));
        self::assertCount(50, $this->names($admin->get(self::PAGE . '?role=nobody')->body), 'An unknown role shows everyone');

        $filtered = $admin->get(self::PAGE . '?role=customer&q=' . rawurlencode('Customer 0'));
        self::assertStringContainsString('Accounts <span>9</span>', $filtered->body);
        self::assertStringNotContainsString('rel="next"', $filtered->body);
        self::assertStringContainsString('No accounts match this search', $admin->get(self::PAGE . '?q=zzzz')->body);
    }

    /** @return array{0:string, 1:int, 2:int} role, is_active, auth_version */
    private function account(int $id): array
    {
        $stmt = $this->env->db->prepare('SELECT role, is_active, auth_version FROM users WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return [(string)$row['role'], (int)$row['is_active'], (int)$row['auth_version']];
    }

    /** @return list<string> the account names listed, in order */
    private function names(string $body): array
    {
        preg_match_all('/<b data-account-name>(.*?)<\/b>/', $body, $matches);
        return array_map(static fn (string $name): string => html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1]);
    }
}
