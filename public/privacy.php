<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

$pageTitle = 'Privacy Notice — Rice Mo’To';
$pageDescription = 'How Rice Mo’To collects, uses and protects your information when you order online.';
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
      <p class="legal-eyebrow">Your information matters</p>
      <h1>Privacy Notice</h1>
      <p class="legal-version">Version <?= h(PRIVACY_NOTICE_VERSION) ?> · Updated November 27, 2026</p>
      <p class="legal-draft-notice"><strong>Draft for review:</strong> The operating legal entity and final privacy details still need confirmation by the business and review by Philippine privacy counsel before production use.</p>
    </header>

    <section>
      <h2>Who is responsible</h2>
      <p>Rice Mo’To is responsible for handling information through this ordering website. The registered legal business or owner name is still to be confirmed. For privacy questions, use the store contact details below.</p>
    </section>

    <section>
      <h2>Information we collect</h2>
      <ul>
        <li>Account details such as your name, email address, phone number, and a securely hashed password. We do not store your password in plain text.</li>
          <li>If you choose “Continue with Google”, Google shares your name, email address and an account ID with us. We don’t receive your Google password, contacts or anything else in your Google account.</li>
        <li>Order details, including items, quantities, options, order and payment status, contact details, delivery instructions, and support requests you choose to send.</li>
        <li>For delivery orders, the address and map coordinates you provide or choose, which are used to estimate delivery distance and fulfill the order.</li>
        <li>Basic service and security records, including account/order activity and hashed IP-based rate-limit identifiers used to limit abusive requests.</li>
        <li>Policy acceptance records that note the policy versions, time, account, and whether acceptance occurred at registration or checkout.</li>
      </ul>
      <p>The website uses essential session and security data. Your browser may also store your cart locally so it remains available while you shop.</p>
    </section>

    <section>
      <h2>How we use it</h2>
      <p>We use this information to create and secure accounts, verify email addresses, prepare and deliver orders, calculate delivery fees, show order history and status, respond to questions, prevent misuse, and maintain business and security records.</p>
    </section>

    <section>
      <h2>Location services and other providers</h2>
      <p>If you enter or pin a delivery location, address lookup may send the address to OpenStreetMap Nominatim. Route-distance requests may send the selected coordinates to OSRM. These services help identify an address and estimate a route; their own handling is subject to their respective terms and privacy practices. Choosing pickup or dine-in does not require delivery coordinates.</p>
      <p>Our hosting and email providers process information needed to run the site and send account verification or security emails. We do not currently use a live card-payment processor; the available payment options are cash on delivery and, in development only, a non-real demo payment.</p>
    </section>

    <section>
      <h2>Retention and your choices</h2>
      <p>We retain information for as long as it is needed to provide the service, manage orders and account security, resolve disputes, and meet applicable legal or business obligations. We are not stating a fixed deletion period in this draft; the retention schedule needs review by the business and counsel.</p>
      <p>You may contact the store to request access to or correction/deletion of information, or to raise a privacy concern. Requests will be reviewed against applicable requirements and legitimate recordkeeping needs.</p>
    </section>

    <section>
      <h2>Keeping information safe</h2>
      <p>We use safeguards such as password hashing, access controls, and security monitoring. No internet service can guarantee absolute security. Please protect your sign-in details and contact us if you believe your account is being misused.</p>
    </section>

    <section id="privacy-contact">
      <h2>Contact</h2>
      <?php if ($contactEmail !== ''): ?><p>Email: <a href="mailto:<?= h($contactEmail) ?>"><?= h($contactEmail) ?></a></p><?php endif; ?>
      <?php if ($contactPhone !== ''): ?><p>Phone: <?= h($contactPhone) ?></p><?php endif; ?>
      <?php if ($contactEmail === '' && $contactPhone === ''): ?><p>Contact the store using the details in the page footer.</p><?php endif; ?>
    </section>
  </article>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
