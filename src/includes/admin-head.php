<?php
$pageTitle = $pageTitle ?? 'Owner workspace — Rice Mo’To';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#202124">
  <link rel="icon" type="image/png" href="/assets/images/rice-moto-seal.png">
  <script src="/assets/js/pwa.js?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/js/pwa.js') ?>" defer></script>
  <title><?= h($pageTitle) ?></title>
  <link rel="preload" href="/assets/fonts/inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/fonts.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/tailwind.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/app.css')) ?>">
  <link rel="stylesheet" href="/assets/css/admin.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/css/admin.css') ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/signout-dialog.css')) ?>">
  <?php if (!empty($profilePasswordPage)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/profile-password.css')) ?>">
  <?php endif; ?>
  <?php if (!empty($accountPageStyles)): ?>
    <link rel="stylesheet" href="/assets/css/account-pages.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/css/account-pages.css') ?>">
  <?php endif; ?>
  <?php if (!empty($showAdminConfirm)): ?>
    <link rel="stylesheet" href="<?= h(asset_url('/assets/css/admin-confirm.css')) ?>">
  <?php endif; ?>
  <?php if (!empty($useMap)): ?>
    <?= map_styles() ?>
  <?php endif; ?>
</head>
