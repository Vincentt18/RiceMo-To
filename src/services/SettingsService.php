<?php
declare(strict_types=1);

/**
 * Admin → Store settings: store details and delivery fees, homepage favorites, and promo codes.
 * Needs the web bootstrap (store hours helpers).
 *
 * Each method takes the submitted form fields, checks them, saves the change and an activity log
 * row in one transaction, and returns the message to show. A refused change throws
 * InvalidArgumentException with a message safe to show; nothing is saved.
 */
final class SettingsService
{
    public const MAX_FAN_FAVORITES = 3;
    private const MAX_FEE_CENTS = 1000000;        // ₱10,000
    private const MAX_PROMO_CENTS = 10000000;     // ₱100,000
    private const MAX_DELIVERY_KM = 500;
    private const MAX_PROMO_USES = 4294967295;    // INT UNSIGNED

    public function __construct(private PDO $pdo, private int $adminId)
    {
    }

    /**
     * Everything the settings page shows: the store settings row, promos (active first, then by
     * code) with how many orders that were not cancelled used each, and every menu item for
     * choosing homepage favorites.
     *
     * @return array{settings: array<string, mixed>, promos: list<array<string, mixed>>, menuItems: list<array<string, mixed>>}
     */
    public function overview(): array
    {
        return [
            'settings' => $this->pdo->query('SELECT * FROM store_settings WHERE id=1')->fetch() ?: [],
            'promos' => $this->pdo->query("SELECT promos.*,
                (SELECT COUNT(*) FROM orders WHERE orders.promo_code=promos.code AND orders.status<>'cancelled') AS uses
                FROM promos ORDER BY active DESC,code")->fetchAll(),
            'menuItems' => $this->pdo->query('SELECT id,name,price,is_featured,is_available FROM menu_items ORDER BY name')->fetchAll(),
        ];
    }

    /** @param array<string, mixed> $form */
    public function saveStoreSettings(array $form): string
    {
        $address = trim((string)($form['address'] ?? ''));
        $contactPhone = trim((string)($form['contact_phone'] ?? ''));
        $contactEmail = trim((string)($form['contact_email'] ?? ''));
        $openTime = normalize_store_time_string(trim((string)($form['open_time'] ?? '')));
        $closeTime = normalize_store_time_string(trim((string)($form['close_time'] ?? '')));
        $businessHours = format_business_hours_display($openTime, $closeTime);
        $lat = filter_var($form['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($form['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $baseCents = Money::toCents((string)($form['base_delivery_fee'] ?? ''));
        $rateCents = Money::toCents((string)($form['per_km_rate'] ?? ''));
        $max = filter_var($form['max_delivery_km'] ?? null, FILTER_VALIDATE_FLOAT);

        if ($address === '' || strlen($address) > 255 || $lat === false || $lat < -90 || $lat > 90 || $lng === false || $lng < -180 || $lng > 180
            || $baseCents < 0 || $rateCents < 0 || $max === false || $max <= 0) {
            throw new InvalidArgumentException('Check your address, coordinates, and non-negative delivery settings.');
        }
        if ($baseCents > self::MAX_FEE_CENTS || $rateCents > self::MAX_FEE_CENTS || $max > self::MAX_DELIVERY_KM) {
            throw new InvalidArgumentException('Delivery fees can be at most ₱10,000 and the delivery distance at most 500 km.');
        }
        if (!self::isValidContactPhone($contactPhone) || strlen($contactEmail) > 190 || ($contactEmail !== '' && filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false)) {
            throw new InvalidArgumentException('Check the phone and email. Phone numbers may contain digits, spaces, and common punctuation.');
        }
        if ($openTime === null || $closeTime === null || $businessHours === '') {
            throw new InvalidArgumentException('Choose valid opening and closing times.');
        }

        Transaction::run($this->pdo, function () use ($form, $address, $contactPhone, $contactEmail, $businessHours, $openTime, $closeTime, $lat, $lng, $baseCents, $rateCents, $max): void {
            $this->pdo->prepare('UPDATE store_settings SET is_open=?,address=?,contact_phone=?,contact_email=?,business_hours=?,open_time=?,close_time=?,latitude=?,longitude=?,base_delivery_fee=?,per_km_rate=?,max_delivery_km=? WHERE id=1')
                ->execute([isset($form['is_open']) ? 1 : 0, $address, $contactPhone, $contactEmail, $businessHours, $openTime, $closeTime, $lat, $lng, Money::fromCents($baseCents), Money::fromCents($rateCents), $max]);
            $this->log('store_settings_updated', 'store_settings', 1);
        });
        return 'Store settings updated.';
    }

    /**
     * Features up to three menu items in the homepage "Fan Favorites"; the rest are un-featured.
     * @param array<string, mixed> $form fan_favorites: list of menu item ids (none clears them)
     */
    public function saveFanFavorites(array $form): string
    {
        $selected = $form['fan_favorites'] ?? [];
        if (!is_array($selected)) {
            throw new InvalidArgumentException('Choose up to three valid fan favorites.');
        }
        $ids = array_values(array_unique(array_map(static function (mixed $value): int {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new InvalidArgumentException('Choose valid menu items for fan favorites.');
            }
            return $id;
        }, $selected)));
        if (count($ids) > self::MAX_FAN_FAVORITES) {
            throw new InvalidArgumentException('Choose no more than three fan favorites.');
        }

        Transaction::run($this->pdo, function () use ($ids): void {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            if ($ids) {
                $check = $this->pdo->prepare("SELECT id FROM menu_items WHERE id IN ($placeholders) FOR UPDATE");
                $check->execute($ids);
                if (count($check->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
                    throw new InvalidArgumentException('One or more selected menu items no longer exist.');
                }
            }
            $this->pdo->exec('UPDATE menu_items SET is_featured=0');
            if ($ids) {
                $this->pdo->prepare("UPDATE menu_items SET is_featured=1 WHERE id IN ($placeholders)")->execute($ids);
            }
            $this->log('fan_favorites_updated', 'homepage', null, json_encode($ids, JSON_THROW_ON_ERROR));
        });
        return 'Homepage fan favorites updated.';
    }

    /** @param array<string, mixed> $form */
    public function createPromo(array $form): string
    {
        $code = strtoupper(trim((string)($form['code'] ?? '')));
        $discountType = (string)($form['discount_type'] ?? '');
        $discountCents = Money::toCents((string)($form['discount_value'] ?? ''));
        $minimumCents = Money::toCents((string)($form['minimum_order'] ?? ''));
        $maxUses = filter_var($form['max_uses'] ?? null, FILTER_VALIDATE_INT);
        $maxUsesPerUser = filter_var($form['max_uses_per_user'] ?? null, FILTER_VALIDATE_INT);

        if (preg_match('/^[A-Z0-9_-]{1,40}$/D', $code) !== 1) {
            throw new InvalidArgumentException('Promo codes may contain only letters, numbers, hyphens, and underscores (up to 40 characters).');
        }
        if (!in_array($discountType, ['fixed', 'percent'], true) || $discountCents <= 0 || ($discountType === 'percent' && $discountCents > 10000) || $minimumCents < 0) {
            throw new InvalidArgumentException('Enter a valid discount and minimum order. Percentage discounts cannot exceed 100%.');
        }
        if ($discountCents > self::MAX_PROMO_CENTS || $minimumCents > self::MAX_PROMO_CENTS) {
            throw new InvalidArgumentException('Discounts and minimum orders can be at most ₱100,000.');
        }
        if ($maxUses === false || $maxUses < 1 || $maxUses > self::MAX_PROMO_USES || $maxUsesPerUser === false || $maxUsesPerUser < 1 || $maxUsesPerUser > $maxUses) {
            throw new InvalidArgumentException('Enter valid usage limits. The per-customer limit must be at least 1 and no greater than the total limit.');
        }
        $startsAt = self::promoTime(trim((string)($form['starts_at'] ?? '')));
        $endsAt = self::promoTime(trim((string)($form['ends_at'] ?? '')));
        if ($startsAt !== null && $endsAt !== null && $startsAt > $endsAt) {
            throw new InvalidArgumentException('The promo end time must be after its start time.');
        }
        $duplicate = $this->pdo->prepare('SELECT id FROM promos WHERE code=?');
        $duplicate->execute([$code]);
        if ($duplicate->fetchColumn()) {
            throw new InvalidArgumentException('A promo with this code already exists.');
        }

        Transaction::run($this->pdo, function () use ($form, $code, $discountType, $discountCents, $minimumCents, $maxUses, $maxUsesPerUser, $startsAt, $endsAt): void {
            $this->pdo->prepare('INSERT INTO promos (code,discount_type,discount_value,minimum_order,max_uses,max_uses_per_user,active,starts_at,ends_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$code, $discountType, Money::fromCents($discountCents), Money::fromCents($minimumCents), $maxUses, $maxUsesPerUser, isset($form['promo_active']) ? 1 : 0, $startsAt, $endsAt]);
            $this->log('promo_created', 'promo', (int)$this->pdo->lastInsertId());
        });
        return 'Promo created.';
    }

    /** @param array<string, mixed> $form promo_id, active (0 or 1) */
    public function setPromoActive(array $form): string
    {
        $promoId = filter_var($form['promo_id'] ?? null, FILTER_VALIDATE_INT);
        $active = filter_var($form['active'] ?? null, FILTER_VALIDATE_INT);
        if ($promoId === false || $promoId < 1 || !in_array($active, [0, 1], true)) {
            throw new InvalidArgumentException('Choose a valid promo status.');
        }
        Transaction::run($this->pdo, function () use ($promoId, $active): void {
            $this->lockPromo($promoId);
            $this->pdo->prepare('UPDATE promos SET active=? WHERE id=?')->execute([$active, $promoId]);
            $this->log($active ? 'promo_activated' : 'promo_deactivated', 'promo', $promoId);
        });
        return $active ? 'Promo activated.' : 'Promo deactivated.';
    }

    /**
     * Deletes a promo. Orders that used it keep their discount and code.
     * @param array<string, mixed> $form
     */
    public function deletePromo(array $form): string
    {
        $promoId = filter_var($form['promo_id'] ?? null, FILTER_VALIDATE_INT);
        if ($promoId === false || $promoId < 1) {
            throw new InvalidArgumentException('Choose a valid promo to delete.');
        }
        Transaction::run($this->pdo, function () use ($promoId): void {
            $this->lockPromo($promoId);
            $this->pdo->prepare('DELETE FROM promos WHERE id=?')->execute([$promoId]);
            $this->log('promo_deleted', 'promo', $promoId);
        });
        return 'Promo deleted.';
    }

    /** Empty, or digits with spaces and common punctuation, up to 32 characters. */
    public static function isValidContactPhone(string $phone): bool
    {
        return $phone === '' || (strlen($phone) <= 32 && preg_match('/^[0-9+().\-\s]+$/D', $phone) === 1 && preg_match('/[0-9]/', $phone) === 1);
    }

    /** A datetime-local value ("2026-03-01T08:00") as MySQL DATETIME, or null when empty. */
    public static function promoTime(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        $issues = DateTimeImmutable::getLastErrors();
        if ($date === false || ($issues !== false && ($issues['warning_count'] > 0 || $issues['error_count'] > 0)) || $date->format('Y-m-d\TH:i') !== $value) {
            throw new InvalidArgumentException('Enter valid promo start and end times.');
        }
        return $date->format('Y-m-d H:i:s');
    }

    private function lockPromo(int $promoId): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM promos WHERE id=? FOR UPDATE');
        $stmt->execute([$promoId]);
        if (!$stmt->fetch()) {
            throw new InvalidArgumentException('Promo not found.');
        }
    }

    private function log(string $action, string $entityType, ?int $entityId, ?string $details = null): void
    {
        $this->pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,?,?,?,?)')
            ->execute([$this->adminId, $action, $entityType, $entityId, $details]);
    }
}
