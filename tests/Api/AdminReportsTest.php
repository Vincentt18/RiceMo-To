<?php
declare(strict_types=1);

/**
 * Admin → Reports (/admin/reports.php): the CSV exports and their activity log entries.
 * The figures themselves are in report_test.php.
 */
final class AdminReportsTest extends ApiTestCase
{
    private const PAGE = '/admin/reports.php';

    public function testExportsEachReportAndLogsIt(): void
    {
        $admin = $this->signedIn('admin', ['email' => 'owner@example.test']);
        $range = '&range=custom&from=2026-11-01&to=2026-11-30';
        $headers = ['summary' => null, 'items' => 'Rank,Item,Category', 'orders' => '"Order number",Date,Time'];

        foreach ($headers as $type => $firstLine) {
            $response = $admin->get(self::PAGE . '?export=' . $type . $range);
            $this->assertStatus(200, $response, $type);
            self::assertStringContainsString('text/csv', $response->header('content-type'));
            self::assertStringContainsString("rice-moto-{$type}-2026-11-01-to-2026-11-30.csv", $response->header('content-disposition'));
            if ($firstLine !== null) {
                self::assertStringContainsString($firstLine, $response->body, $type);
            }
        }

        $logs = $this->env->db->query("SELECT user_id, entity_type, entity_id, details_json FROM activity_logs WHERE action='report_exported' ORDER BY id")->fetchAll();
        self::assertCount(3, $logs);
        foreach (array_keys($headers) as $index => $type) {
            self::assertSame([$this->userId('owner@example.test'), 'report', null], [(int)$logs[$index]['user_id'], $logs[$index]['entity_type'], $logs[$index]['entity_id']]);
            self::assertSame(['type' => $type, 'from' => '2026-11-01', 'to' => '2026-11-30'], json_decode($logs[$index]['details_json'], true));
        }

        $this->assertStatus(200, $admin->get(self::PAGE . '?export=passwords' . $range));
        self::assertSame(3, $this->rowCount('activity_logs', "action='report_exported'"), 'An unknown export shows the page instead');
    }
}
