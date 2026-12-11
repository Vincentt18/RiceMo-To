<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The parts of the admin services that need no database. */
final class AdminHelpersTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function auditEntries(): iterable
    {
        $entry = static fn (string $action, ?string $type, ?int $id, ?int $userId = 7, ?string $name = 'Ana', ?string $target = null): array
            => ['action' => $action, 'entity_type' => $type, 'entity_id' => $id, 'user_id' => $userId, 'name' => $name, 'target_name' => $target];
        yield 'order' => [$entry('order_status_confirmed', 'order', 12), 'Ana confirmed Order #12'];
        yield 'promo' => [$entry('promo_created', 'promo', 3), 'Ana created promo #3'];
        yield 'store settings' => [$entry('store_settings_updated', 'store_settings', 1), 'Ana updated store settings'];
        yield 'no actor' => [$entry('order_status_cancelled', 'order', 5, null, null), 'System cancelled Order #5'];
        yield 'unknown action' => [$entry('rider_online', 'user', 7), 'Ana updated account #7'];
        yield 'unknown type' => [$entry('thing_done', 'delivery_zone', 4), 'Ana updated delivery zone #4'];
        yield 'team member' => [$entry('team_member_created', 'user', 9, 7, 'Owner', 'Ben'), 'Owner added team member Ben'];
        yield 'deleted team member' => [$entry('team_password_reset', 'user', 9, 7, 'Owner'), 'Owner made a temporary password for account #9'];
        yield 'own shift' => [$entry('shift_time_in', 'user', 7), 'Ana timed in'];
        yield 'shift for someone else' => [$entry('shift_time_out', 'user', 9, 7, 'Owner', 'Ben'), 'Owner timed out Ben'];
        yield 'timesheet' => [$entry('timesheet_exported', 'report', null), 'Ana exported the staff timesheet'];
    }

    /** @param array<string, mixed> $entry */
    #[DataProvider('auditEntries')]
    public function testAuditLogDescribesEntries(array $entry, string $expected): void
    {
        self::assertSame($expected, AuditLog::describe($entry));
    }

    public function testAuditLogLabels(): void
    {
        self::assertSame('Order dispatched', AuditLog::label('order_status_out_for_delivery'));
        self::assertSame('Rider online', AuditLog::label('rider_online'));
    }

    public function testSlugs(): void
    {
        self::assertSame('chicken-pork-bowls', MenuCatalogService::slugify('Chicken & Pork Bowls', 'menu'));
        self::assertSame('banera-sides', MenuCatalogService::slugify('  Bañera & Sides ', 'category'));
        self::assertSame('cafe-con-leche', MenuCatalogService::slugify('Café con Leche', 'menu'));
        self::assertMatchesRegularExpression('/^menu-[a-f0-9]{8}$/', MenuCatalogService::slugify('!!!', 'menu'));
    }

    public function testPromoTimes(): void
    {
        self::assertNull(SettingsService::promoTime(''));
        self::assertSame('2026-03-01 08:00:00', SettingsService::promoTime('2026-03-01T08:00'));
        foreach (['2026-02-30T08:00', '2026-03-01 08:00', '2026-03-01T8:00', 'tomorrow'] as $bad) {
            try {
                SettingsService::promoTime($bad);
                self::fail("Accepted {$bad}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testContactPhones(): void
    {
        foreach (['', '0917 123 4567', '+63 (43) 123-4567', '043.123.4567'] as $good) {
            self::assertTrue(SettingsService::isValidContactPhone($good), $good);
        }
        foreach (['call me', '()-', '0917#123', str_repeat('1', 33)] as $bad) {
            self::assertFalse(SettingsService::isValidContactPhone($bad), $bad);
        }
    }
}
