<?php
declare(strict_types=1);

/**
 * URL of a file under public/ with "?v=<last modified time>" added, e.g.
 * asset_url('/assets/css/app.css') → '/assets/css/app.css?v=1796873503'.
 *
 * Browsers, the host and the app's service worker cache /assets/ files for a long time. The
 * version changes whenever the file changes, so phones fetch the new copy instead of keeping
 * an old stylesheet or script. Use it for every <link href> and <script src> under /assets/.
 */
function asset_url(string $publicPath): string
{
    $version = (int)@filemtime(dirname(__DIR__, 2) . '/public' . $publicPath);
    return $version > 0 ? $publicPath . '?v=' . $version : $publicPath;
}
