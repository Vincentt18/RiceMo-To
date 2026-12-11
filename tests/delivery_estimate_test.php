<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\delivery_estimate_test.php
// Covers the fallback used when the free routing service (OSRM) is down.
require_once __DIR__ . '/../src/services/DeliveryService.php';

$assertNear = static function (float $expected, float $actual, float $tolerance, string $message): void {
    if (abs($expected - $actual) > $tolerance) {
        throw new RuntimeException("$message: expected about $expected, got $actual");
    }
};
$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$assertNear(0.0, DeliveryService::straightLineMeters(14.5995, 120.9842, 14.5995, 120.9842), 0.01, 'Same point is 0 m apart');
// One degree of latitude is about 111.2 km everywhere.
$assertNear(111195.0, DeliveryService::straightLineMeters(14.0, 121.0, 15.0, 121.0), 50.0, 'One degree of latitude');
// Manila City Hall to Quezon Memorial Circle: about 9.5 km in a straight line.
$assertNear(9500.0, DeliveryService::straightLineMeters(14.5896, 120.9811, 14.6516, 121.0493), 600.0, 'Manila to Quezon City');
$assertSame(
    DeliveryService::straightLineMeters(14.5896, 120.9811, 14.6516, 121.0493),
    DeliveryService::straightLineMeters(14.6516, 121.0493, 14.5896, 120.9811),
    'Distance is the same in both directions'
);

$assertSame(1.3, DeliveryService::ROAD_FACTOR, 'Road factor');
$assertSame(5, DeliveryService::estimateMinutes(0), 'Very short trips still take at least 5 minutes');
$assertSame(5, DeliveryService::estimateMinutes(1000), '1 km rounds up to the 5-minute minimum');
$assertSame(24, DeliveryService::estimateMinutes(10000), '10 km at 25 km/h is 24 minutes');
$assertSame(13, DeliveryService::estimateMinutes(5001), 'Partial minutes round up');

// Route line for the checkout map: OSRM sends [lng, lat]; the map needs [lat, lng].
$assertSame([[13.8318, 120.6298], [13.8354, 120.6332]], DeliveryService::routePath([[120.6298, 13.8318], [120.6332, 13.8354]]), 'Coordinates are swapped to [lat, lng]');
$assertSame(null, DeliveryService::routePath(null), 'Missing geometry gives no line');
$assertSame(null, DeliveryService::routePath([[120.6, 13.8]]), 'A single point is not a line');
$assertSame([[13.8, 120.6], [13.9, 120.7]], DeliveryService::routePath([[120.6, 13.8], ['x', 1], [200, 13], [120.7, 13.9]]), 'Bad points are dropped');
$long = [];
for ($i = 0; $i < 1000; $i++) $long[] = [120 + $i / 1000, 13 + $i / 1000];
$thinned = DeliveryService::routePath($long);
$assertSame(DeliveryService::MAX_PATH_POINTS, count($thinned), 'Long routes are thinned');
$assertSame([13.0, 120.0], $thinned[0], 'Thinning keeps the start');
$assertSame([13.999, 120.999], $thinned[count($thinned) - 1], 'Thinning keeps the end');

// Route saved on the order (orders.delivery_route_json) for the rider and customer maps.
$saved = DeliveryService::encodeRoute([[13.83, 120.62], [13.84, 120.63]], 12);
$assertSame(['path' => [[13.83, 120.62], [13.84, 120.63]], 'minutes' => 12], DeliveryService::decodeRoute($saved), 'Saved route reads back');
$assertSame(['path' => null, 'minutes' => 7], DeliveryService::decodeRoute(DeliveryService::encodeRoute(null, 7)), 'Estimated route has no path');
$assertSame(null, DeliveryService::encodeRoute([[13.83, 120.62]], null), 'No travel time, nothing saved');
$assertSame(null, DeliveryService::decodeRoute(null), 'Older orders have no saved route');
$assertSame(null, DeliveryService::decodeRoute('not json'), 'Broken data is ignored');
$assertSame(['path' => null, 'minutes' => 5], DeliveryService::decodeRoute('{"path":[[999,1],["x",2]],"minutes":5}'), 'Bad saved points are dropped');

// Routing providers: OSRM and OpenRouteService responses, and settings checks.
$osrm = DeliveryService::parseOsrm(['code' => 'Ok', 'routes' => [['distance' => 930.4, 'duration' => 118.2, 'geometry' => ['coordinates' => [[120.6298, 13.8318], [120.6332, 13.8354]]]]]]);
$assertSame(['distance' => 930.4, 'duration' => 118.2, 'path' => [[13.8318, 120.6298], [13.8354, 120.6332]]], $osrm, 'OSRM route is read');
$assertSame(null, DeliveryService::parseOsrm(['code' => 'NoRoute', 'routes' => []]), 'OSRM "no route" is a failure');
$assertSame(null, DeliveryService::parseOsrm(null), 'OSRM network failure');
$ors = DeliveryService::parseOrs(['features' => [['properties' => ['summary' => ['distance' => 1210.5, 'duration' => 160.0]], 'geometry' => ['coordinates' => [[120.6298, 13.8318], [120.6332, 13.8354]]]]]]);
$assertSame(['distance' => 1210.5, 'duration' => 160.0, 'path' => [[13.8318, 120.6298], [13.8354, 120.6332]]], $ors, 'OpenRouteService route is read');
$assertSame(0.0, DeliveryService::parseOrs(['features' => [['properties' => ['summary' => []], 'geometry' => ['coordinates' => []]]]])['distance'], 'ORS leaves out zero distance');
$assertSame(null, DeliveryService::parseOrs(['error' => ['code' => 2003, 'message' => 'Access denied']]), 'ORS error (e.g. bad key) is a failure');
$assertSame(false, DeliveryService::orsKeyIsValid(''), 'No ORS key');
$assertSame(false, DeliveryService::orsKeyIsValid('abc def'), 'Malformed ORS key');
$assertSame(true, DeliveryService::orsKeyIsValid('5b3ce3597851110001cf6248a1b2c3d4e5f6a7b8c9d0e1f2'), 'ORS key accepted');
$assertSame(DeliveryService::DEFAULT_OSRM_URL, DeliveryService::osrmBaseUrl(''), 'Default OSRM server');
$assertSame('https://osrm.example.com', DeliveryService::osrmBaseUrl('https://osrm.example.com/'), 'Own OSRM server');
$assertSame(DeliveryService::DEFAULT_OSRM_URL, DeliveryService::osrmBaseUrl('http://osrm.example.com'), 'Plain http is refused');

echo "Delivery estimate tests passed.\n";
