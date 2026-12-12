<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

$pageTitle = 'Terms — Rice Mo’To';
$pageDescription = 'The terms for ordering from Rice Mo’To online: orders, payment, delivery and cancellations.';
$contact = db()->query('SELECT contact_email,contact_phone FROM store_settings WHERE id=1')->fetch() ?: [];
$contactEmail = trim((string)($contact['contact_email'] ?? ''));
$contactPhone = trim((string)($contact['contact_phone'] ?? ''));
require __DIR__ . '/../src/includes/head.php';
?>
<body><?php require __DIR__ . '/../src/includes/navbar.php'; ?>
<main class="legal-page">
  <a class="legal-back-link" href="/index.php">← Back to Rice Mo’To</a>
  <article class="legal-document">
    <header>
      <p class="legal-eyebrow">Ordering with Rice Mo’To</p>
      <h1>Terms</h1>
      <p class="legal-version">Version <?= h(TERMS_VERSION) ?> · Updated November 27, 2026</p>
      <p class="legal-draft-notice"><strong>Draft for review:</strong> The legal business name and final terms need confirmation by the business and review by Philippine counsel before production use.</p>
    </header>

    <section>
      <h2>Orders and availability</h2>
      <p>When you place an order, we check the current menu, availability, options, and prices on the server. An order is first recorded as pending and remains subject to store confirmation. The order total shown after server verification is the amount associated with that order.</p>
      <p>Please provide accurate contact information and delivery details. Delivery availability and fees depend on the location and service area shown during checkout.</p>
    </section>

    <section>
      <h2>Payment</h2>
      <p>Cash on delivery is the normal payment option. A demo online-payment option may appear only in development mode; it does not process or collect real money. This site does not currently have a live card-payment processor.</p>
    </section>

    <section>
      <h2>Cancellations</h2>
      <p>You may cancel your own order online while its status is still <strong>Pending</strong>. Once the store accepts the order and its status changes, online cancellation is no longer available. Contact the store if you need help with an order that is no longer pending.</p>
      <p>Cancellation does not automatically issue a refund. If you believe a payment was collected, contact the store so the payment can be reviewed.</p>
    </section>

    <section>
      <h2>Refund questions</h2>
      <p>There is no in-site refund request or automatic refund feature at this time. For a payment or refund question, contact the store directly. Any request will be reviewed individually and handled subject to applicable consumer rights and law; this draft does not promise a particular outcome or timeline.</p>
    </section>

    <section>
      <h2>Accounts and acceptable use</h2>
      <p>Keep your account credentials private and notify us if you suspect unauthorized access. Do not misuse the website, interfere with its operation, or submit information you are not authorized to provide.</p>
    </section>

    <section>
      <h2>Changes and contact</h2>
      <p>We may update these terms as the service changes. The version shown above identifies the current published draft. Continued use after an update will be handled in accordance with applicable requirements.</p>
      <?php if ($contactEmail !== ''): ?><p>Email: <a href="mailto:<?= h($contactEmail) ?>"><?= h($contactEmail) ?></a></p><?php endif; ?>
      <?php if ($contactPhone !== ''): ?><p>Phone: <?= h($contactPhone) ?></p><?php endif; ?>
      <?php if ($contactEmail === '' && $contactPhone === ''): ?><p>Contact the store using the details in the page footer.</p><?php endif; ?>
    </section>
  </article>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
