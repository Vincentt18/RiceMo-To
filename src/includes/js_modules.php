<?php
declare(strict_types=1);

/**
 * Loads a page script written as ES modules: public/assets/js/<feature>/main.js, which imports
 * its neighbours and public/assets/js/shared/*.js.
 *
 * Every module gets a "?v=<modified time>" URL through an import map, like the ?v= on ordinary
 * script tags. Without it a phone could run a new main.js with an old cached module after an
 * update (the service worker serves /assets/ from its cache first) and the page would break.
 * Browsers without import maps still work; they just load the plain URLs.
 *
 * One call per page (a page has one import map).
 */
function js_module(string $feature): string
{
    if (preg_match('/^[a-z0-9-]+$/', $feature) !== 1) {
        throw new InvalidArgumentException('Invalid script feature name');
    }
    $base = dirname(__DIR__, 2) . '/public/assets/js';
    $imports = [];
    foreach (['shared', $feature] as $dir) {
        foreach (glob($base . '/' . $dir . '/*.js') ?: [] as $file) {
            $url = '/assets/js/' . $dir . '/' . basename($file);
            $imports[$url] = $url . '?v=' . (int)@filemtime($file);
        }
    }
    $entry = '/assets/js/' . $feature . '/main.js';
    if (!isset($imports[$entry])) {
        throw new RuntimeException('Missing script ' . $entry);
    }
    $map = json_encode(['imports' => $imports], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    return '<script type="importmap" nonce="' . h(csp_nonce()) . '">' . $map . "</script>\n"
        . '<script type="module" src="' . h($imports[$entry]) . '"></script>';
}
