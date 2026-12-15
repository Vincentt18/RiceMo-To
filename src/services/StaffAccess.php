<?php
declare(strict_types=1);

/**
 * What a staff account may do, by its position (users.staff_position):
 *
 *   all      Kitchen and counter: everything staff can do (every staff account before positions).
 *   cashier  The counter: POS sales, table bills, order slips and bills, handing orders over
 *            (Complete, Dispatch, Reassign rider) and cancelling. Money passes through these.
 *   cook     The kitchen: accepting new orders, Start preparing, Mark ready, sold out.
 *
 * Both can open the kitchen board, accept new orders and print kitchen tickets (auto-print too).
 * Admins can do everything. Pages and endpoints still check the role (staff/admin) first; this
 * narrows what a staff member can do inside them. The position is read fresh from the database
 * on every request, so a change on the Team page applies at once.
 */
final class StaffAccess
{
    public const COUNTER = 'counter';
    public const KITCHEN = 'kitchen';

    /** Position => label shown to admins and on the staff member's own screen. */
    public const POSITIONS = ['all' => 'Kitchen and counter', 'cashier' => 'Cashier', 'cook' => 'Cook'];

    private const ABILITIES = [
        'all' => [self::COUNTER, self::KITCHEN],
        'cashier' => [self::COUNTER],
        'cook' => [self::KITCHEN],
    ];

    /** @param array<string, mixed> $user the signed-in account */
    public static function position(array $user): string
    {
        $position = (string)($user['staff_position'] ?? 'all');
        return isset(self::POSITIONS[$position]) ? $position : 'all';
    }

    /** @param array<string, mixed> $user */
    public static function can(array $user, string $ability): bool
    {
        return match ($user['role'] ?? '') {
            'admin' => true,
            'staff' => in_array($ability, self::ABILITIES[self::position($user)], true),
            default => false,
        };
    }

    /**
     * Abilities for the page scripts: {"counter": bool, "kitchen": bool}.
     * @param array<string, mixed> $user
     * @return array{counter: bool, kitchen: bool}
     */
    public static function abilities(array $user): array
    {
        return ['counter' => self::can($user, self::COUNTER), 'kitchen' => self::can($user, self::KITCHEN)];
    }

    /**
     * "Cashier", "Cook" or "Kitchen and counter" for staff; the role for anyone else.
     * @param array<string, mixed> $user
     */
    public static function label(array $user): string
    {
        $role = (string)($user['role'] ?? '');
        return $role === 'staff' ? self::POSITIONS[self::position($user)] : ucfirst($role);
    }

    /** The ability needed to move an order to $status on the kitchen board; null: any staff. */
    public static function abilityForStatus(string $status): ?string
    {
        return match ($status) {
            'preparing', 'ready' => self::KITCHEN,
            'completed', 'out_for_delivery', 'cancelled' => self::COUNTER,
            default => null,
        };
    }

    /** Why it was refused, safe to show. */
    public static function refusal(string $ability): string
    {
        return $ability === self::COUNTER
            ? 'Only a cashier or the owner can do this. Ask the counter.'
            : 'Only the kitchen (a cook) or the owner can do this. Ask the kitchen.';
    }
}
