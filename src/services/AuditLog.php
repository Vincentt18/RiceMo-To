<?php
declare(strict_types=1);

/**
 * The admin audit log (activity_logs): reading recent entries and describing them in plain words,
 * such as "Ana confirmed Order #12" or "Owner timed out Ben".
 */
final class AuditLog
{
    /** Filter names for actions. Anything missing is shown from its code ("rider_online" → "Rider online"). */
    private const LABELS = [
        'order_created' => 'Order placed',
        'report_exported' => 'Report exported',
        'timesheet_exported' => 'Timesheet exported',
        'team_member_created' => 'Team member added',
        'team_password_reset' => 'Team password reset',
        'shift_time_in' => 'Time in',
        'shift_time_out' => 'Time out',
        'shift_added' => 'Time entry added',
        'shift_edited' => 'Time entry corrected',
        'shift_deleted' => 'Time entry deleted',
        'cod_remittance_confirmed' => 'COD remittance confirmed',
        'delivery_completed' => 'Delivery completed',
        'order_status_confirmed' => 'Order confirmed',
        'order_status_preparing' => 'Order preparing',
        'order_status_ready' => 'Order marked ready',
        'order_status_out_for_delivery' => 'Order dispatched',
        'order_status_completed' => 'Order completed',
        'order_status_cancelled' => 'Order cancelled',
        'inventory_stock_in' => 'Stock received',
        'inventory_wastage' => 'Inventory wastage recorded',
        'ingredient_created' => 'Ingredient added',
        'ingredient_updated' => 'Ingredient updated',
        'ingredient_deleted' => 'Ingredient deleted',
        'recipe_updated' => 'Recipe updated',
        'category_created' => 'Category created',
        'category_deleted' => 'Category deleted',
        'menu_created' => 'Menu item added',
        'menu_updated' => 'Menu item updated',
        'menu_deleted' => 'Menu item deleted',
        'menu_sold_out' => 'Dish marked sold out',
        'menu_back_on_sale' => 'Dish back on sale',
        'addon_sold_out' => 'Add-on marked sold out',
        'addon_back_on_sale' => 'Add-on back on sale',
        'addon_created' => 'Add-on created',
        'addon_deleted' => 'Add-on deleted',
        'user_updated' => 'Account access updated',
        'store_settings_updated' => 'Store settings updated',
        'fan_favorites_updated' => 'Homepage favorites updated',
        'promo_created' => 'Promo created',
        'promo_activated' => 'Promo activated',
        'promo_deactivated' => 'Promo deactivated',
        'promo_deleted' => 'Promo deleted',
        'table_created' => 'Table added',
        'table_renamed' => 'Table renamed',
        'table_activated' => 'Table taking QR orders',
        'table_deactivated' => 'Table stopped QR orders',
        'table_code_changed' => 'Table QR code replaced',
        'table_bill_settled' => 'Table bill settled',
        'qr_ordering_enabled' => 'QR table ordering turned on',
        'qr_ordering_disabled' => 'QR table ordering turned off',
    ];

    /** What the person did, placed between their name and the thing. Anything missing: "updated". */
    private const VERBS = [
        'order_created' => 'created',
        'cod_remittance_confirmed' => 'confirmed COD remittance for',
        'delivery_completed' => 'completed delivery for',
        'order_status_confirmed' => 'confirmed',
        'order_status_preparing' => 'started preparing',
        'order_status_ready' => 'marked ready',
        'order_status_out_for_delivery' => 'dispatched',
        'order_status_completed' => 'completed',
        'order_status_cancelled' => 'cancelled',
        'inventory_stock_in' => 'recorded stock received for',
        'inventory_wastage' => 'recorded wastage for',
        'ingredient_created' => 'added',
        'ingredient_updated' => 'updated',
        'ingredient_deleted' => 'deleted',
        'recipe_updated' => 'updated recipe for',
        'category_created' => 'created',
        'category_deleted' => 'deleted',
        'menu_created' => 'added',
        'menu_updated' => 'updated',
        'menu_deleted' => 'deleted',
        'menu_sold_out' => 'marked sold out',
        'menu_back_on_sale' => 'put back on sale',
        'addon_sold_out' => 'marked sold out',
        'addon_back_on_sale' => 'put back on sale',
        'addon_created' => 'added',
        'addon_deleted' => 'deleted',
        'user_updated' => 'updated access for',
        'store_settings_updated' => 'updated',
        'fan_favorites_updated' => 'updated',
        'promo_created' => 'created',
        'promo_activated' => 'activated',
        'promo_deactivated' => 'deactivated',
        'promo_deleted' => 'deleted',
        'report_exported' => 'exported',
        'timesheet_exported' => 'exported',
        'team_member_created' => 'added team member',
        'team_password_reset' => 'made a temporary password for',
        'shift_time_in' => 'timed in',
        'shift_time_out' => 'timed out',
        'shift_added' => 'added a time entry for',
        'shift_edited' => 'corrected a time entry for',
        'shift_deleted' => 'deleted a time entry for',
        'table_created' => 'added',
        'table_renamed' => 'renamed',
        'table_activated' => 'turned on QR orders for',
        'table_deactivated' => 'turned off QR orders for',
        'table_code_changed' => 'replaced the QR code of',
        'table_bill_settled' => 'settled',
        'qr_ordering_enabled' => 'turned on QR table ordering in',
        'qr_ordering_disabled' => 'turned off QR table ordering in',
    ];

    /**
     * Adds one entry: $actorId did $action to the $entityType with $entityId (null: no single one,
     * such as an export), with optional $details saved as JSON.
     *
     * @param array<string, mixed>|null $details
     */
    public static function record(PDO $pdo, int $actorId, string $action, string $entityType, ?int $entityId = null, ?array $details = null): void
    {
        $pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,?,?,?,?)')
            ->execute([$actorId, $action, $entityType, $entityId, $details === null ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    /**
     * The newest entries, with the actor's name and, for entries about an account, that account's name.
     * @return list<array<string, mixed>>
     */
    public static function recent(PDO $pdo, int $limit = 100): array
    {
        $stmt = $pdo->prepare("SELECT l.action,l.entity_type,l.entity_id,l.user_id,l.created_at,u.name,t.name AS target_name FROM activity_logs l LEFT JOIN users u ON u.id=l.user_id LEFT JOIN users t ON t.id=l.entity_id AND l.entity_type='user' ORDER BY l.created_at DESC LIMIT " . max(1, $limit));
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public static function label(string $action): string
    {
        return self::LABELS[$action] ?? ucfirst(str_replace('_', ' ', $action));
    }

    /**
     * The person who did it, or "System" for automatic changes.
     * @param array<string, mixed> $entry
     */
    public static function actor(array $entry): string
    {
        return (string)($entry['name'] ?? '') ?: 'System';
    }

    /** @param array<string, mixed> $entry a row from recent() */
    public static function describe(array $entry): string
    {
        $action = (string)$entry['action'];
        $entityId = (int)($entry['entity_id'] ?? 0);
        $entity = match ($entry['entity_type']) {
            'order' => 'Order #' . $entityId,
            'ingredient' => 'ingredient #' . $entityId,
            'menu_item' => 'menu item #' . $entityId,
            'addon' => 'add-on #' . $entityId,
            'category' => 'category #' . $entityId,
            'user' => 'account #' . $entityId,
            'promo' => 'promo #' . $entityId,
            'dining_table' => 'table #' . $entityId,
            'table_session' => 'table bill #' . $entityId,
            'homepage' => 'homepage favorites',
            'store_settings' => 'store settings',
            'report' => 'a sales report',
            default => str_replace('_', ' ', (string)$entry['entity_type']) . ($entityId ? ' #' . $entityId : ''),
        };
        $target = (string)($entry['target_name'] ?? ('account #' . $entityId));
        if ($action === 'timesheet_exported') {
            $entity = 'the staff timesheet';
        }
        if (in_array($action, ['team_member_created', 'team_password_reset'], true)) {
            $entity = $target;
        }
        if (str_starts_with($action, 'shift_')) {
            // "Ana timed in" for themselves; "Owner timed out Ben" when an admin did it.
            $entity = (int)($entry['user_id'] ?? 0) === $entityId ? '' : $target;
        }
        return trim(self::actor($entry) . ' ' . (self::VERBS[$action] ?? 'updated') . ' ' . $entity);
    }
}
