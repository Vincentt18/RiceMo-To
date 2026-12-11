<?php
declare(strict_types=1);

/*
 * Map setup shared by every page with a map (checkout, orders, rider, POS).
 *
 * Leaflet is served from public/assets/vendor/leaflet (no CDN). Map images ("tiles") come from:
 *   - MAP_TILE_URL in .env, if set to an https:// URL with {z}, {x} and {y}; otherwise
 *   - MapTiler, if MAPTILER_API_KEY is set; otherwise
 *   - the free OpenStreetMap tile server (fine for a small shop; fair-use policy applies).
 */

const LEAFLET_VERSION = '1.9.4';
const OSM_TILE_URL = 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';
const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors';

/** @return array{url: string, attribution: string, maxZoom: int, provider: string} */
function map_tile_config(): array
{
    load_project_env();
    $custom = trim((string)env_value('MAP_TILE_URL'));
    if (map_tile_url_is_valid($custom)) {
        $attribution = trim((string)env_value('MAP_TILE_ATTRIBUTION'));
        return [
            'url' => $custom,
            // Plain text only: this value comes from .env and is shown inside the map.
            'attribution' => $attribution !== '' ? htmlspecialchars($attribution, ENT_QUOTES, 'UTF-8') : OSM_ATTRIBUTION,
            'maxZoom' => 19,
            'provider' => 'custom',
        ];
    }
    $mapTilerKey = trim((string)env_value('MAPTILER_API_KEY'));
    if (preg_match('/^[A-Za-z0-9_-]{8,128}$/', $mapTilerKey) === 1) {
        return [
            // 256-pixel raster tiles, the size Leaflet expects by default.
            'url' => 'https://api.maptiler.com/maps/streets-v2/256/{z}/{x}/{y}.png?key=' . rawurlencode($mapTilerKey),
            'attribution' => '<a href="https://www.maptiler.com/copyright/" target="_blank" rel="noopener">&copy; MapTiler</a> ' . OSM_ATTRIBUTION,
            'maxZoom' => 19,
            'provider' => 'maptiler',
        ];
    }
    return ['url' => OSM_TILE_URL, 'attribution' => OSM_ATTRIBUTION, 'maxZoom' => 19, 'provider' => 'openstreetmap'];
}

function map_tile_url_is_valid(string $url): bool
{
    return $url !== ''
        && str_starts_with($url, 'https://')
        && str_contains($url, '{z}') && str_contains($url, '{x}') && str_contains($url, '{y}')
        && filter_var(str_replace(['{s}', '{z}', '{x}', '{y}', '{r}'], ['a', '1', '1', '1', ''], $url), FILTER_VALIDATE_URL) !== false;
}

function map_asset_version(string $publicPath): int
{
    return (int)@filemtime(dirname(__DIR__, 2) . '/public' . $publicPath);
}

/** <link> tags for Leaflet and the route-map styles. Put inside <head>. */
function map_styles(): string
{
    return '<link rel="stylesheet" href="/assets/vendor/leaflet/leaflet.css?v=' . LEAFLET_VERSION . '">' . "\n"
        . '  <link rel="stylesheet" href="/assets/css/route-map.css?v=' . map_asset_version('/assets/css/route-map.css') . '">';
}

/**
 * Leaflet, the tile settings (window.RiceMotoMapTiles) and, optionally, the route-map helper.
 * $defer must match how the page's own script is loaded so they run in order.
 */
function map_scripts(bool $defer = false, bool $withRouteMap = false): string
{
    $attr = $defer ? ' defer' : '';
    $config = json_encode(map_tile_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
    $html = '<script nonce="' . h(csp_nonce()) . '">window.RiceMotoMapTiles=' . $config . ';</script>' . "\n"
        . '<script src="/assets/vendor/leaflet/leaflet.js?v=' . LEAFLET_VERSION . '"' . $attr . '></script>';
    if ($withRouteMap) {
        $html .= "\n" . '<script src="/assets/js/route-map.js?v=' . map_asset_version('/assets/js/route-map.js') . '"' . $attr . '></script>';
    }
    return $html;
}
