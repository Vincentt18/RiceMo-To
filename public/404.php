<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

// Shown for any address that doesn't exist (ErrorDocument 404 in .htaccess and public/.htaccess).
// Deliberately light: no database, no scripts, so a mistyped or crawled address costs almost
// nothing on hosts that limit requests and CPU, and it still works if the database is down.
http_response_code(404);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <meta name="theme-color" content="#18181b">
  <link rel="icon" type="image/png" href="/assets/images/rice-moto-seal.png">
  <title>Page not found — Rice Mo’To</title>
  <style nonce="<?= h(csp_nonce()) ?>">
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1.5rem; box-sizing: border-box;
      background: #f7f5ef; color: #202124; font: 16px/1.5 Inter, system-ui, -apple-system, "Segoe UI", sans-serif; }
    main { width: min(100%, 28rem); padding: 2rem; border: 1px solid #e5e2db; border-radius: 1.25rem; background: #fff;
      box-shadow: 0 12px 32px rgb(32 33 36 / 6%); text-align: center; }
    img { width: 4.5rem; height: 4.5rem; border-radius: 50%; }
    p.eyebrow { margin: 1rem 0 0.25rem; color: #8a4c00; font-size: 0.72rem; font-weight: 800; letter-spacing: 0.12em; text-transform: uppercase; }
    h1 { margin: 0 0 0.75rem; font-size: 1.5rem; line-height: 1.3; }
    p { margin: 0 0 1rem; color: #565b63; }
    .actions { display: grid; gap: 0.6rem; margin-top: 1.5rem; }
    a { display: block; padding: 0.75rem 1rem; border: 1px solid #c9c3b8; border-radius: 999px; background: #fff;
      color: #202124; font-weight: 700; text-decoration: none; }
    a.primary { border-color: #f59e0b; background: #f59e0b; color: #18181b; }
    a:hover { border-color: #202124; }
    a:focus-visible { outline: 3px solid #f59e0b; outline-offset: 2px; }
  </style>
</head>
<body>
  <main>
    <img src="/assets/images/rice-moto-seal.png" alt="Rice Mo’To" width="72" height="72">
    <p class="eyebrow">Page not found</p>
    <h1>We couldn’t find that page</h1>
    <p>The link may be old or mistyped. Our menu is still right here, and the rice is still hot.</p>
    <div class="actions">
      <a class="primary" href="/index.php#menu">See the menu</a>
      <a href="/customer/orders.php">Track my order</a>
      <a href="/index.php">Go to the home page</a>
    </div>
  </main>
</body>
</html>
