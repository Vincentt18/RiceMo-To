<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\map_config_test.php
// Which map images (tiles) the site uses, depending on .env settings.
if (!function_exists('load_project_env')) {
    function load_project_env(): void {}
}
if (!function_exists('env_value')) {
    function env_value(string $key): string|false
    {
        return $GLOBALS['testEnv'][$key] ?? false;
    }
}
require_once __DIR__ . '/../src/includes/map_config.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$GLOBALS['testEnv'] = [];
$assertSame('openstreetmap', map_tile_config()['provider'], 'No settings: OpenStreetMap');
$assertSame(OSM_TILE_URL, map_tile_config()['url'], 'OpenStreetMap tile address');

$GLOBALS['testEnv'] = ['MAPTILER_API_KEY' => 'AbCdEf123456'];
$config = map_tile_config();
$assertSame('maptiler', $config['provider'], 'MapTiler key: MapTiler tiles');
$assertSame('https://api.maptiler.com/maps/streets-v2/256/{z}/{x}/{y}.png?key=AbCdEf123456', $config['url'], 'MapTiler tile address');
$assertSame(true, str_contains($config['attribution'], 'OpenStreetMap'), 'MapTiler still credits OpenStreetMap');

$GLOBALS['testEnv'] = ['MAPTILER_API_KEY' => 'bad key"><script>'];
$assertSame('openstreetmap', map_tile_config()['provider'], 'Malformed MapTiler key is ignored');

$GLOBALS['testEnv'] = ['MAP_TILE_URL' => 'https://tiles.example.com/{z}/{x}/{y}.png', 'MAP_TILE_ATTRIBUTION' => '© Example <b>Maps</b>', 'MAPTILER_API_KEY' => 'AbCdEf123456'];
$config = map_tile_config();
$assertSame('custom', $config['provider'], 'MAP_TILE_URL wins over MapTiler');
$assertSame('© Example &lt;b&gt;Maps&lt;/b&gt;', $config['attribution'], 'Custom credit is shown as plain text');

foreach (['http://tiles.example.com/{z}/{x}/{y}.png', 'https://tiles.example.com/{z}/{x}.png', 'javascript:alert(1)//{z}{x}{y}'] as $bad) {
    $GLOBALS['testEnv'] = ['MAP_TILE_URL' => $bad];
    $assertSame('openstreetmap', map_tile_config()['provider'], "Rejected tile address: $bad");
}

echo "Map config tests passed.\n";
