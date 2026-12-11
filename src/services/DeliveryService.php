<?php
declare(strict_types=1);

final class DeliveryService
{
    public function __construct(private PDO $pdo) {}

    public function quote(float $lat, float $lng): array
    {
        $settings = $this->pdo->query('SELECT latitude,longitude,max_delivery_km,base_delivery_fee,per_km_rate FROM store_settings WHERE id=1')->fetch();
        if (!$settings) {
            throw new RuntimeException('Store delivery settings are unavailable');
        }
        $route = $this->findRoute((float)$settings['latitude'], (float)$settings['longitude'], $lat, $lng);
        $estimated = false;
        $path = null;
        if ($route !== null) {
            $distanceMeters = (int)round($route['distance']);
            $durationMinutes = max(1, (int)ceil($route['duration'] / 60));
            $path = $route['path'];
        } else {
            // Every routing service is down or slow. Estimate instead of refusing the order:
            // straight-line distance x ROAD_FACTOR approximates the road distance.
            $estimated = true;
            $distanceMeters = (int)round(self::straightLineMeters((float)$settings['latitude'], (float)$settings['longitude'], $lat, $lng) * self::ROAD_FACTOR);
            $durationMinutes = self::estimateMinutes($distanceMeters);
            error_log(sprintf('Route service unavailable; using estimated distance of %.2f km', $distanceMeters / 1000));
        }
        $distance = $distanceMeters / 1000;
        if ($distance > (float)$settings['max_delivery_km']) {
            throw new InvalidArgumentException('Delivery address is outside our service area');
        }
        $baseFeeCents = Money::toCents((string)$settings['base_delivery_fee']);
        $perKmCents = Money::toCents((string)$settings['per_km_rate']);
        $distanceFeeCents = Money::multiplyRatio($perKmCents, $distanceMeters, 1000);
        return [
            'distance_km' => round($distance, 2),
            'duration_minutes' => $durationMinutes,
            'delivery_fee' => Money::fromCents($baseFeeCents + $distanceFeeCents),
            'distance_estimated' => $estimated,
            // Road path as [lat, lng] pairs for the checkout map; null when the distance is estimated.
            'route_path' => $path,
        ];
    }

    public const DEFAULT_OSRM_URL = 'https://router.project-osrm.org';
    public const ORS_URL = 'https://api.openrouteservice.org/v2/directions/driving-car';

    /**
     * Road route from the store to the customer, trying each configured service in turn:
     * OpenRouteService (when ORS_API_KEY is set), then OSRM (OSRM_URL, or the free demo server).
     * Returns ['distance' => meters, 'duration' => seconds, 'path' => [[lat,lng],...]|null] or null.
     */
    private function findRoute(float $fromLat, float $fromLng, float $toLat, float $toLng): ?array
    {
        load_project_env();
        $orsKey = trim((string)env_value('ORS_API_KEY'));
        if (self::orsKeyIsValid($orsKey)) {
            $url = self::ORS_URL . sprintf('?start=%.7F,%.7F&end=%.7F,%.7F', $fromLng, $fromLat, $toLng, $toLat);
            $route = self::parseOrs(http_get_json($url, 4, 'delivery route', ['Authorization: ' . $orsKey]));
            if ($route !== null) return $route;
            error_log('OpenRouteService gave no route; trying OSRM.');
        }
        $osrmBase = self::osrmBaseUrl((string)env_value('OSRM_URL'));
        $url = $osrmBase . sprintf('/route/v1/driving/%.7F,%.7F;%.7F,%.7F?overview=full&geometries=geojson', $fromLng, $fromLat, $toLng, $toLat);
        return self::parseOsrm(http_get_json($url, 4, 'delivery route'));
    }

    public static function orsKeyIsValid(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9=_-]{20,300}$/', $key) === 1;
    }

    /** OSRM_URL must be an https:// address; anything else falls back to the free demo server. */
    public static function osrmBaseUrl(string $configured): string
    {
        $url = rtrim(trim($configured), '/');
        if ($url === '' || !str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false || str_contains($url, '?')) {
            return self::DEFAULT_OSRM_URL;
        }
        return $url;
    }

    /** Reads an OSRM /route response. */
    public static function parseOsrm(?array $response): ?array
    {
        $route = $response['routes'][0] ?? null;
        if (($response['code'] ?? '') !== 'Ok' || !is_array($route)
            || !is_numeric($route['distance'] ?? null) || !is_numeric($route['duration'] ?? null)) {
            return null;
        }
        return [
            'distance' => (float)$route['distance'],
            'duration' => (float)$route['duration'],
            'path' => self::routePath($route['geometry']['coordinates'] ?? null),
        ];
    }

    /** Reads an OpenRouteService GeoJSON directions response. */
    public static function parseOrs(?array $response): ?array
    {
        $feature = $response['features'][0] ?? null;
        $summary = is_array($feature) ? ($feature['properties']['summary'] ?? null) : null;
        if (!is_array($summary)) return null;
        // ORS leaves out zero values, e.g. when the pin is at the store.
        $distance = $summary['distance'] ?? 0;
        $duration = $summary['duration'] ?? 0;
        if (!is_numeric($distance) || !is_numeric($duration)) return null;
        return [
            'distance' => (float)$distance,
            'duration' => (float)$duration,
            'path' => self::routePath($feature['geometry']['coordinates'] ?? null),
        ];
    }

    /** Most points sent to the browser for the route line. */
    public const MAX_PATH_POINTS = 300;

    /**
     * Converts OSRM GeoJSON [lng, lat] coordinates to [lat, lng] pairs, dropping bad points
     * and thinning long routes to MAX_PATH_POINTS (first and last points are kept).
     */
    public static function routePath(mixed $coordinates): ?array
    {
        if (!is_array($coordinates)) return null;
        $points = [];
        foreach ($coordinates as $point) {
            if (!is_array($point) || !isset($point[0], $point[1]) || !is_numeric($point[0]) || !is_numeric($point[1])) continue;
            $lng = (float)$point[0];
            $lat = (float)$point[1];
            if (abs($lat) > 90 || abs($lng) > 180) continue;
            $points[] = [round($lat, 6), round($lng, 6)];
        }
        $count = count($points);
        if ($count < 2) return null;
        if ($count <= self::MAX_PATH_POINTS) return $points;
        $thinned = [];
        $step = ($count - 1) / (self::MAX_PATH_POINTS - 1);
        for ($i = 0; $i < self::MAX_PATH_POINTS; $i++) {
            $thinned[] = $points[(int)round($i * $step)];
        }
        return $thinned;
    }

    /** Saved on the order at checkout (orders.delivery_route_json). Null for non-delivery orders. */
    public static function encodeRoute(?array $path, mixed $minutes): ?string
    {
        if ($minutes === null || !is_numeric($minutes)) return null;
        $clean = $path === null ? null : self::cleanPath($path);
        return json_encode(['path' => $clean, 'minutes' => max(1, (int)$minutes)], JSON_THROW_ON_ERROR);
    }

    /**
     * Reads a saved route back. Returns ['path' => [[lat,lng],...]|null, 'minutes' => int]
     * or null if nothing usable was saved. The path is null when the distance was estimated.
     */
    public static function decodeRoute(?string $json): ?array
    {
        if ($json === null || $json === '') return null;
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['minutes']) || !is_numeric($data['minutes'])) return null;
        $path = is_array($data['path'] ?? null) ? self::cleanPath($data['path']) : null;
        return ['path' => $path, 'minutes' => max(1, (int)$data['minutes'])];
    }

    /** Keeps only valid [lat, lng] pairs; null if fewer than two remain. */
    private static function cleanPath(array $path): ?array
    {
        $points = [];
        foreach ($path as $point) {
            if (!is_array($point) || !isset($point[0], $point[1]) || !is_numeric($point[0]) || !is_numeric($point[1])) continue;
            $lat = (float)$point[0];
            $lng = (float)$point[1];
            if (abs($lat) > 90 || abs($lng) > 180) continue;
            $points[] = [$lat, $lng];
        }
        return count($points) >= 2 ? array_slice($points, 0, self::MAX_PATH_POINTS) : null;
    }

    /** Roads are rarely straight: typical city road distance is about 1.3x the straight line. */
    public const ROAD_FACTOR = 1.3;

    /** Great-circle (haversine) distance between two points, in meters. */
    public static function straightLineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $earthRadius * asin(min(1.0, sqrt($a)));
    }

    /** Rough motorbike travel time at about 25 km/h in town, at least 5 minutes. */
    public static function estimateMinutes(int $distanceMeters): int
    {
        return max(5, (int)ceil($distanceMeters / 1000 / 25 * 60));
    }
}
