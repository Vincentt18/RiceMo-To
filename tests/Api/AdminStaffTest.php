<?php
declare(strict_types=1);

/**
 * Admin → Staff & attendance (/admin/staff.php): timing people in and out, adding entries, and
 * the timesheet export. The rules for shifts themselves are in shift_test.php.
 */
final class AdminStaffTest extends ApiTestCase
{
    private const PAGE = '/admin/staff.php';

    public function testTimesPeopleInAndOutByName(): void
    {
        $admin = $this->signedIn('admin');
        $sam = $this->createUser('staff', ['name' => 'Sam Santos']);
        $rico = $this->createUser('rider', ['name' => 'Rico Reyes']);

        $this->assertFlash('Sam Santos is timed in.', false, $admin, ['action' => 'clock_in', 'user_id' => (string)$sam['id']]);
        self::assertSame(1, $this->rowCount('staff_shifts', 'user_id=? AND clock_out_at IS NULL', [$sam['id']]));
        $this->assertFlash('Sam Santos is timed out.', false, $admin, ['action' => 'clock_out', 'user_id' => (string)$sam['id']]);
        self::assertSame(0, $this->rowCount('staff_shifts', 'user_id=? AND clock_out_at IS NULL', [$sam['id']]));

        $this->assertFlash('Entry added for Rico Reyes.', false, $admin, [
            'action' => 'save_entry', 'user_id' => (string)$rico['id'],
            'clock_in' => date('Y-m-d', strtotime('-1 day')) . 'T08:00', 'clock_out' => date('Y-m-d', strtotime('-1 day')) . 'T17:00',
            'reason' => 'Forgot to time in',
        ]);
        $shiftId = (int)$this->value('SELECT id FROM staff_shifts WHERE user_id=?', [$rico['id']]);
        $this->assertFlash('Entry corrected.', false, $admin, [
            'action' => 'save_entry', 'shift_id' => (string)$shiftId,
            'clock_in' => date('Y-m-d', strtotime('-1 day')) . 'T09:00', 'clock_out' => date('Y-m-d', strtotime('-1 day')) . 'T17:00',
            'reason' => 'Arrived at nine',
        ]);
        $this->assertFlash('Entry deleted.', false, $admin, ['action' => 'delete_entry', 'shift_id' => (string)$shiftId, 'reason' => 'Duplicate']);
    }

    public function testRefusesChangesItCannotMake(): void
    {
        $admin = $this->signedIn('admin');
        $customer = $this->createUser('customer');
        $this->assertFlash('Choose who to time in.', true, $admin, ['action' => 'clock_in']);
        $this->assertFlash('Choose who to time out.', true, $admin, ['action' => 'clock_out', 'user_id' => 'x']);
        $this->assertFlash('Choose a staff member or rider.', true, $admin, ['action' => 'save_entry']);
        $this->assertFlash('Choose an entry to delete.', true, $admin, ['action' => 'delete_entry']);
        $this->assertFlash('Unknown action.', true, $admin, ['action' => 'promote']);
        $this->assertFlash('Only active staff and riders can time in.', true, $admin, ['action' => 'clock_in', 'user_id' => (string)$customer['id']]);
        self::assertSame(0, $this->rowCount('staff_shifts'));
    }

    public function testReturnsToTheSameFilters(): void
    {
        $admin = $this->signedIn('admin');
        $sam = $this->createUser('staff');
        $response = $admin->postForm(self::PAGE, ['action' => 'clock_in', 'user_id' => (string)$sam['id'],
            'return_query' => 'range=custom&from=2026-12-01&to=2026-12-07&person=' . $sam['id'] . '&evil=1&from_bad=x']);
        $this->assertStatus(303, $response);
        self::assertSame('/admin/staff.php?range=custom&from=2026-12-01&to=2026-12-07&person=' . $sam['id'], $response->header('location'));
    }

    public function testExportsTheTimesheetAndLogsIt(): void
    {
        $admin = $this->signedIn('admin', ['email' => 'owner@example.test']);
        $sam = $this->createUser('staff', ['name' => 'Sam Santos']);
        $this->env->db->prepare("INSERT INTO staff_shifts (user_id,clock_in_at,clock_out_at) VALUES (?,'2026-12-02 08:00:00','2026-12-02 16:30:00')")->execute([$sam['id']]);

        $response = $admin->get(self::PAGE . '?export=timesheet&range=custom&from=2026-12-01&to=2026-12-07&person=' . $sam['id']);
        $this->assertStatus(200, $response);
        self::assertStringContainsString('text/csv', $response->header('content-type'));
        self::assertStringContainsString('rice-moto-timesheet-2026-12-01-to-2026-12-07.csv', $response->header('content-disposition'));
        self::assertStringContainsString('"Sam Santos",Staff,2026-12-02,08:00,16:30,8.50,Complete', $response->body);

        $admin->get(self::PAGE . '?export=timesheet&range=custom&from=2026-12-01&to=2026-12-07');
        $logs = $this->env->db->query("SELECT user_id, entity_type, entity_id, details_json FROM activity_logs WHERE action='timesheet_exported' ORDER BY id")->fetchAll();
        self::assertCount(2, $logs);
        self::assertSame([$this->userId('owner@example.test'), 'report', null], [(int)$logs[0]['user_id'], $logs[0]['entity_type'], $logs[0]['entity_id']]);
        self::assertEquals(['from' => '2026-12-01', 'to' => '2026-12-07', 'person' => $sam['id']], json_decode($logs[0]['details_json'], true));
        self::assertSame(['from' => '2026-12-01', 'to' => '2026-12-07', 'person' => null], json_decode($logs[1]['details_json'], true));
    }

    /**
     * Submits a change, which redirects back; the next page shows this message.
     * @param array<string, string> $form
     */
    private function assertFlash(string $message, bool $isError, Browser $admin, array $form): void
    {
        $this->assertStatus(303, $admin->postForm(self::PAGE, $form), $message);
        $page = $admin->get(self::PAGE);
        $this->assertStatus(200, $page);
        self::assertSame($message, $page->flash());
        self::assertSame($isError, $page->isErrorFlash(), $message);
    }
}
