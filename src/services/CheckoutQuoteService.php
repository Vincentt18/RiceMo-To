<?php
declare(strict_types=1);

final class CheckoutQuoteService
{
    private const MAX_ADDRESS_PIN_GAP_KM = 1.0;

    public function __construct(private PDO $pdo) {}

    public static function normalizePhilippinePhone(string $phone): string
    {
        $normalized = preg_replace('/[\s().-]+/', '', trim($phone));
        if (is_string($normalized) && preg_match('/^09\d{9}$/', $normalized)) {
            return $normalized;
        }
        if (is_string($normalized) && preg_match('/^\+639\d{9}$/', $normalized)) {
            return '0' . substr($normalized, 3);
        }
        throw new InvalidArgumentException('Enter a valid Philippine mobile number (09XX or +63 format).');
    }

    public function prepareDelivery(array $data, bool $requireDeliveryLocation): array
    {
        $type = (string)($data['order_type'] ?? 'delivery');
        if (!in_array($type, ['delivery', 'takeout', 'dine_in'], true)) {
            throw new InvalidArgumentException('Choose a valid order type');
        }

        $prepared = [
            'order_type' => $type,
            'delivery_fee' => '0.00',
            'distance_km' => null,
            'duration_minutes' => null,
            'route_path' => null,
            'delivery_lat' => null,
            'delivery_lng' => null,
            'delivery_address' => '',
        ];
        if ($type !== 'delivery') {
            return $prepared;
        }

        $address = trim((string)($data['delivery_address'] ?? ''));
        if (strlen($address) > 500) {
            throw new InvalidArgumentException('Delivery address must be 500 characters or fewer');
        }
        $rawLat = $data['delivery_lat'] ?? null;
        $rawLng = $data['delivery_lng'] ?? null;
        if (($rawLat === null || $rawLat === '') !== ($rawLng === null || $rawLng === '')) {
            throw new InvalidArgumentException('Choose a complete delivery location');
        }

        $lat = null;
        $lng = null;
        if ($rawLat !== null && $rawLat !== '' && $rawLng !== null && $rawLng !== '') {
            $lat = filter_var($rawLat, FILTER_VALIDATE_FLOAT);
            $lng = filter_var($rawLng, FILTER_VALIDATE_FLOAT);
            if ($lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
                throw new InvalidArgumentException('Choose a valid delivery location');
            }
            $lat = (float)$lat;
            $lng = (float)$lng;
            if ($address !== '') {
                $addressLocation = $this->geocodeAddress($address);
                if (self::coordinateDistanceKm($lat, $lng, $addressLocation['lat'], $addressLocation['lng']) > self::MAX_ADDRESS_PIN_GAP_KM) {
                    throw new InvalidArgumentException('The delivery pin is more than 1 km from the address. Update the address or move the pin closer.');
                }
                $address = $addressLocation['address'];
            }
        } elseif ($address !== '') {
            $geocoded = $this->geocodeAddress($address);
            $lat = $geocoded['lat'];
            $lng = $geocoded['lng'];
            $address = $geocoded['address'];
        } elseif ($requireDeliveryLocation) {
            throw new InvalidArgumentException('Enter your delivery address and pin or verify it');
        }

        $prepared['delivery_lat'] = $lat;
        $prepared['delivery_lng'] = $lng;
        $prepared['delivery_address'] = $address;
        if ($lat !== null && $lng !== null) {
            if ($address === '') {
                throw new InvalidArgumentException('Enter your delivery address');
            }
            $route = (new DeliveryService($this->pdo))->quote($lat, $lng);
            $prepared['delivery_fee'] = $route['delivery_fee'];
            $prepared['distance_km'] = $route['distance_km'];
            $prepared['duration_minutes'] = $route['duration_minutes'];
            $prepared['route_path'] = $route['route_path'] ?? null;
        }

        return $prepared;
    }

    public function quote(array $data, array $preparedDelivery, ?int $userId = null): array
    {
        $items = $data['items'] ?? [];
        if (!is_array($items) || !$items || count($items) > 40) {
            throw new InvalidArgumentException('Add at least one menu item');
        }

        $type = (string)($data['order_type'] ?? 'delivery');
        if (!in_array($type, ['delivery', 'takeout', 'dine_in'], true)) {
            throw new InvalidArgumentException('Choose a valid order type');
        }
        if (($preparedDelivery['order_type'] ?? null) !== $type) {
            throw new InvalidArgumentException('Delivery details do not match the selected order type');
        }

        $resolved = [];
        $subtotalCents = 0;
        $menu = $this->pdo->prepare(
            'SELECT id,name,image_url,price,is_available,NOT ' . MenuRepository::notSoldOutSql('menu_items') . ' AS sold_out,'
            . 'EXISTS(SELECT 1 FROM recipes WHERE menu_item_id=menu_items.id) AS has_recipe FROM menu_items WHERE id=? LOCK IN SHARE MODE'
        );
        $addon = $this->pdo->prepare('SELECT id,name,price,is_available,NOT ' . MenuRepository::notSoldOutSql('addons') . ' AS sold_out FROM addons WHERE id=? LOCK IN SHARE MODE');

        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Invalid item in order');
            }
            $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || !$quantity || $quantity > 50) {
                throw new InvalidArgumentException('Invalid item quantity');
            }
            $menu->execute([$id]);
            $product = $menu->fetch();
            if (!$product || !(int)$product['is_available'] || !(int)$product['has_recipe']) {
                throw new DomainException('A selected item is unavailable');
            }
            if ((int)$product['sold_out']) {
                throw new DomainException($product['name'] . ' is sold out for now. Please remove it from your cart.');
            }

            $unitPriceCents = Money::toCents((string)$product['price']);
            $options = [];
            $requestedAddons = $item['addons'] ?? [];
            if (!is_array($requestedAddons)) {
                throw new InvalidArgumentException('Invalid add-on selection');
            }
            $addonIds = [];
            foreach ($requestedAddons as $requestedAddon) {
                $addonId = filter_var(
                    is_array($requestedAddon) ? ($requestedAddon['id'] ?? null) : $requestedAddon,
                    FILTER_VALIDATE_INT
                );
                if (!$addonId) {
                    throw new InvalidArgumentException('Invalid add-on selected');
                }
                $addonIds[$addonId] = $addonId;
            }
            if (count($addonIds) > 8) {
                throw new InvalidArgumentException('Choose no more than 8 add-ons per meal');
            }
            foreach ($addonIds as $addonId) {
                $addon->execute([$addonId]);
                $extra = $addon->fetch();
                if (!$extra || !(int)$extra['is_available']) {
                    throw new DomainException('A selected add-on is unavailable');
                }
                if ((int)$extra['sold_out']) {
                    throw new DomainException($extra['name'] . ' is sold out for now. Please remove it from your meal.');
                }
                $extraPriceCents = Money::toCents((string)$extra['price']);
                $unitPriceCents += $extraPriceCents;
                $options[] = [
                    'addon_id' => (int)$extra['id'],
                    'name' => (string)$extra['name'],
                    'price' => Money::fromCents($extraPriceCents),
                ];
            }

            $spice = (string)($item['spice'] ?? 'regular');
            if (!in_array($spice, ['mild', 'regular', 'extra-hot'], true)) {
                throw new InvalidArgumentException('Invalid spice level');
            }
            if ($spice !== 'regular') {
                $options[] = ['spice' => $spice];
            }

            $lineTotalCents = $unitPriceCents * $quantity;
            $subtotalCents += $lineTotalCents;
            $resolved[] = [
                'id' => (int)$product['id'],
                'name' => (string)$product['name'],
                'image_url' => (string)($product['image_url'] ?? ''),
                'quantity' => $quantity,
                'unit_price' => Money::fromCents($unitPriceCents),
                'line_total' => Money::fromCents($lineTotalCents),
                'options' => $options,
            ];
        }

        $deliveryFeeCents = Money::toCents((string)($preparedDelivery['delivery_fee'] ?? '0.00'));
        $distanceKm = $preparedDelivery['distance_km'];
        $durationMinutes = $preparedDelivery['duration_minutes'];
        $lat = $preparedDelivery['delivery_lat'];
        $lng = $preparedDelivery['delivery_lng'];
        $address = (string)$preparedDelivery['delivery_address'];

        $promoCode = strtoupper(trim((string)($data['promo_code'] ?? '')));
        $discountCents = 0;
        if ($promoCode !== '') {
            if (strlen($promoCode) > 40) {
                throw new DomainException('That promo code is invalid');
            }
            $promoStmt = $this->pdo->prepare(
                'SELECT * FROM promos WHERE code=? AND active=1 AND (starts_at IS NULL OR starts_at<=NOW()) AND (ends_at IS NULL OR ends_at>=NOW()) FOR UPDATE'
            );
            $promoStmt->execute([$promoCode]);
            $promo = $promoStmt->fetch();
            if (!$promo || $subtotalCents < Money::toCents((string)$promo['minimum_order'])) {
                throw new DomainException('That promo code is invalid or does not meet the minimum order');
            }
            $usageStmt = $this->pdo->prepare("SELECT COUNT(*) FROM orders WHERE promo_code=? AND status<>'cancelled'");
            $usageStmt->execute([$promoCode]);
            if ((int)$usageStmt->fetchColumn() >= (int)$promo['max_uses']) {
                throw new DomainException('That promo code has reached its maximum number of uses');
            }
            if ($userId !== null) {
                $userUsageStmt = $this->pdo->prepare("SELECT COUNT(*) FROM orders WHERE promo_code=? AND user_id=? AND status<>'cancelled'");
                $userUsageStmt->execute([$promoCode, $userId]);
                if ((int)$userUsageStmt->fetchColumn() >= (int)$promo['max_uses_per_user']) {
                    throw new DomainException('You have reached the usage limit for that promo code');
                }
            }
            $promoValueCents = Money::toCents((string)$promo['discount_value']);
            $discountCents = $promo['discount_type'] === 'percent'
                ? Money::percentageOf($subtotalCents, min($promoValueCents, 10000))
                : min($subtotalCents, $promoValueCents);
        }

        $totalCents = $type === 'delivery' && $lat === null
            ? null
            : max(0, $subtotalCents - $discountCents + $deliveryFeeCents);

        return [
            'order_type' => $type,
            'lines' => $resolved,
            'subtotal' => Money::fromCents($subtotalCents),
            'delivery_fee' => $lat === null && $type === 'delivery' ? null : Money::fromCents($deliveryFeeCents),
            'distance_km' => $distanceKm,
            'duration_minutes' => $durationMinutes,
            'route_path' => $preparedDelivery['route_path'] ?? null,
            'discount' => Money::fromCents($discountCents),
            'total' => $totalCents === null ? null : Money::fromCents($totalCents),
            'promo_code' => $promoCode,
            'delivery_lat' => $lat,
            'delivery_lng' => $lng,
            'delivery_address' => $address,
        ];
    }

    private static function coordinateDistanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);
        $haversine = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lngDelta / 2) ** 2;
        return 2 * 6371.0088 * asin(min(1, sqrt($haversine)));
    }

    private function geocodeAddress(string $address): array
    {
        if (strlen($address) < 5) {
            throw new InvalidArgumentException('Enter a more complete delivery address');
        }

        $params = http_build_query([
            'format' => 'jsonv2',
            'addressdetails' => '1',
            'countrycodes' => 'ph',
            'limit' => '1',
            'q' => $address,
        ]);
        $this->waitForNominatimSlot();
        $results = http_get_json('https://nominatim.openstreetmap.org/search?' . $params, 8, 'checkout geocoding');
        if (!is_array($results) || !isset($results[0]['lat'], $results[0]['lon'], $results[0]['display_name'])) {
            throw new RuntimeException('Could not find that address. You can try another spelling or pin it on the map.');
        }
        $lat = filter_var($results[0]['lat'], FILTER_VALIDATE_FLOAT);
        $lng = filter_var($results[0]['lon'], FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false) {
            throw new RuntimeException('Could not resolve that address. Pin it on the map or try another address.');
        }
        return [
            'lat' => (float)$lat,
            'lng' => (float)$lng,
            'address' => substr(trim((string)$results[0]['display_name']), 0, 500),
        ];
    }

    private function waitForNominatimSlot(): void
    {
        $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ricemoto-nominatim-rate.lock';
        $lock = fopen($path, 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Address lookup is temporarily unavailable. Pin your address on the map or try again shortly.');
        }

        rewind($lock);
        $lastRequest = (float)stream_get_contents($lock);
        $delay = 1.0 - (microtime(true) - $lastRequest);
        if ($delay > 0) {
            usleep((int)ceil($delay * 1000000));
        }
        rewind($lock);
        ftruncate($lock, 0);
        fwrite($lock, (string)microtime(true));
        fflush($lock);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
