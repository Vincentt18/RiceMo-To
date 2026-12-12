<?php
$pageTitle = $pageTitle ?? 'Rice Mo’To — Rice meals made for the ride';
// Shown by search engines and in link previews (Facebook, Messenger, Viber…). A page can set its own.
$pageDescription = $pageDescription ?? 'Hot, fresh rice meals from Rice Mo’To. Order online for delivery, pickup or dine-in, and track your order live.';
$siteRoot = site_root_url();
$pagePath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$pageUrl = $siteRoot . ($pagePath === '/index.php' ? '/' : $pagePath);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#18181b">
  <meta name="description" content="<?= h($pageDescription) ?>">
  <link rel="canonical" href="<?= h($pageUrl) ?>">
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="Rice Mo’To">
  <meta property="og:title" content="<?= h($pageTitle) ?>">
  <meta property="og:description" content="<?= h($pageDescription) ?>">
  <meta property="og:url" content="<?= h($pageUrl) ?>">
  <meta property="og:image" content="<?= h($siteRoot) ?>/assets/images/share-preview.jpg">
  <meta property="og:image:width" content="1200">
  <meta property="og:image:height" content="630">
  <meta property="og:image:alt" content="Inside Rice Mo’To: wooden tables and the glowing bicycle on the wall.">
  <meta property="og:locale" content="en_PH">
  <meta name="twitter:card" content="summary_large_image">
  <link rel="icon" type="image/png" href="/assets/images/rice-moto-seal.png">
  <link rel="manifest" href="/manifest.webmanifest">
  <link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="Rice Mo’To">
  <script src="/assets/js/pwa.js?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/js/pwa.js') ?>" defer></script>
  <?php if (!empty($showPreloader)): ?>
    <script nonce="<?= h(csp_nonce()) ?>">(()=>{const root=document.documentElement;if(window.matchMedia('(prefers-reduced-motion: reduce)').matches)return;root.classList.add('home-entrance-enabled');try{if(sessionStorage.getItem('riceMotoPreloaderShown')==='1')return;sessionStorage.setItem('riceMotoPreloaderShown','1');root.classList.add('preloader-active')}catch{root.classList.add('preloader-active')}})()</script>
    <noscript><style nonce="<?= h(csp_nonce()) ?>">.site-preloader{display:none!important}</style></noscript>
  <?php endif; ?>
  <title><?= h($pageTitle) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&family=Bricolage+Grotesque:opsz,wght@12..96,700;12..96,800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/tailwind.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/app.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/nav-tabs.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/site-sections.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/site-layout.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/cart-dialog.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/signout-dialog.css')) ?>">
  <?php if (!empty($profilePasswordPage)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/profile-password.css')) ?>">
  <?php endif; ?>
  <?php if (!empty($accountPageStyles)): ?>
    <link rel="stylesheet" href="/assets/css/account-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/css/account-pages.css') ?>">
  <?php endif; ?>
  <?php if (!empty($loginPageStyles)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/login-page.css')) ?>">
  <?php endif; ?>
  <?php /* On every page: the Privacy Notice and Terms open in a dialog from any page (legal-dialog.js). */ ?>
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/legal-pages.css')) ?>">
  <?php if (!empty($checkoutPage)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/checkout.css')) ?>">
  <?php endif; ?>
  <?php if (!empty($showAdminConfirm)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/admin-confirm.css')) ?>">
  <?php endif; ?>
  <?php if (!empty($deliveryProofPage)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/delivery-proof.css')) ?>">
  <?php endif; ?>
  <?php if (!empty($showDeliveryAreaChecker)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/delivery-area.css')) ?>">
  <?php endif; ?>
  <?php if (!empty($showPreloader)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/preloader.css')) ?>">
    <script src="<?= h(asset_url('/assets/js/preloader.js')) ?>" defer></script>
  <?php endif; ?>
  <?php if (!empty($useMap)): ?>
    <?= map_styles() ?>
  <?php endif; ?>
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/typography.css')) ?>">
</head>
