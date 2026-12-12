<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

// The sitemap for search engines, served at /sitemap.xml (a rewrite rule in .htaccess and
// public/.htaccess). Addresses are built from APP_URL, so it works on any domain. Only public
// pages are listed; robots.txt keeps search engines out of accounts, ordering and staff pages.
$pages = ['/', '/privacy.php', '/terms.php'];
$root = site_root_url();

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=86400');
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', "\n";
foreach ($pages as $path) {
    echo '  <url><loc>', htmlspecialchars($root . $path, ENT_XML1 | ENT_QUOTES, 'UTF-8'), '</loc></url>', "\n";
}
echo '</urlset>', "\n";
