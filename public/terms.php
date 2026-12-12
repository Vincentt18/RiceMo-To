<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

$pageTitle = 'Terms — Rice Mo’To';
$pageDescription = 'The terms for ordering from Rice Mo’To online: orders, payment, delivery, cancellations and refunds.';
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
      <p class="legal-version">Version <?= h(TERMS_VERSION) ?> · Updated December 13, 2026</p>
      <p class="legal-draft-notice"><strong>Draft for review:</strong> These terms describe how ordering on this website works today. The business’s registered name and the final wording still need to be confirmed by the business and reviewed by Philippine counsel.</p>
    </header>

    <section>
      <h2>About these terms</h2>
      <p>These terms apply when you create an account or order from Rice Mo’To through this website. You accept them, together with our <a href="/privacy.php">Privacy Notice</a>, when you sign up and each time you place an order. Nothing in these terms takes away your rights as a consumer under Philippine law, including the Consumer Act of the Philippines (Republic Act No. 7394).</p>
    </section>

    <section>
      <h2>Your account</h2>
      <p>You need an account with a confirmed email address to order online. Give your real name and a mobile number where the store and rider can reach you, keep your password private, and tell us straight away if you think someone else is using your account. You are responsible for orders placed from your account. We may suspend an account that is used to place fake orders, misuse promo codes or harm the service or our team.</p>
    </section>

    <section>
      <h2>Placing an order</h2>
      <ul>
        <li>Orders can only be placed while the store is open for orders. Our hours are shown on the site.</li>
        <li>Prices, availability and options are checked again when you place your order. The total shown when your order is placed (food, options, delivery fee and any promo discount) is the amount you pay.</li>
        <li>A new order is <strong>pending</strong> until the store confirms it. We may decline or cancel an order, for example if an item runs out, the address can’t be reached or the store has to close. If that happens after you paid online, you get a full refund (see <em>Refunds</em>).</li>
        <li>Menu photos show how a dish is usually served. Portions and garnishes may vary slightly.</li>
        <li>If you have a food allergy, contact the store before ordering. We can’t guarantee that any dish is free of a particular allergen.</li>
      </ul>
    </section>

    <section>
      <h2>Delivery, pickup and dine-in</h2>
      <ul>
        <li>We deliver only within the area set by the store. The site tells you if your address is too far.</li>
        <li>Your delivery fee is a base fee plus a rate per kilometre of the route from the store to your map pin, and is shown before you order. Your map pin must be within 1 km of the address you type, so the rider can find you.</li>
        <li>Arrival times are estimates. Traffic, weather and busy hours can delay an order.</li>
        <li>Please be available at your address and reachable by phone. The rider takes a photo when handing over your order, as proof of delivery.</li>
        <li>For pickup and dine-in, collect your order at the store once it is ready.</li>
      </ul>
    </section>

    <section>
      <h2>Payment</h2>
      <ul>
        <li><strong>Cash:</strong> pay the rider when your delivery arrives, or pay at the counter for pickup and dine-in. Please have the exact amount ready if you can.</li>
        <li><strong>Pay online</strong> (when offered at checkout): pay through PayMongo, our payment provider, with one of the options it shows, such as GCash, Maya or a card. PayMongo’s own terms also apply to the payment, and it emails you a receipt. We don’t see or store your card or e-wallet details.</li>
        <li>An online order is prepared only after the payment goes through. If it isn’t paid within 30 minutes, the order is cancelled automatically. If a payment arrives after an order was cancelled, it is refunded automatically.</li>
      </ul>
    </section>

    <section>
      <h2>Cancelling an order</h2>
      <p>You can cancel your own order on the <em>My orders</em> page while it is still <strong>pending</strong>. Once the store has confirmed it, the kitchen has started cooking, so please contact the store; whether it can still be cancelled depends on how far along it is.</p>
    </section>

    <section>
      <h2>Refunds and problems with an order</h2>
      <ul>
        <li>When an order you paid online is cancelled, by you or by the store, the full amount is refunded to the account or card you paid with. Refunds usually appear within 5 to 10 business days, depending on your payment provider.</li>
        <li>Cash orders that are cancelled before you pay cost you nothing.</li>
        <li>If something is wrong with your order (a missing or wrong item, or a problem with the food), contact the store as soon as possible, ideally the same day, with your order number and, if you can, a photo. We will look into it and make it right, for example with a replacement or a refund, in line with your rights under the law.</li>
      </ul>
    </section>

    <section>
      <h2>Promo codes</h2>
      <p>Promo codes can be used while they are active and have limits on how many times they can be used, overall and per customer. One code can be used per order. Codes have no cash value and may end at any time, but a code that was accepted when you placed your order still applies to that order.</p>
    </section>

    <section>
      <h2>Ratings</h2>
      <p>You can rate a completed order, and change your rating, for 14 days after it was completed. Please keep comments honest and respectful. Ratings help us improve and are seen by the store’s team.</p>
    </section>

    <section>
      <h2>Using the website</h2>
      <p>Don’t misuse the website: don’t place fake orders, try to get into other people’s accounts, interfere with how the site works, or send information you aren’t allowed to share. The site’s design, text and photos belong to Rice Mo’To or are used with permission. We work to keep the site available, but it may sometimes be down for maintenance or because of problems with our hosting or other services.</p>
    </section>

    <section>
      <h2>Changes, law and contact</h2>
      <p>We may update these terms when the service changes, and will show the new version and date above. The version in force when you place an order applies to that order. These terms are governed by the laws of the Philippines.</p>
      <?php if ($contactEmail !== ''): ?><p>Email: <a href="mailto:<?= h($contactEmail) ?>"><?= h($contactEmail) ?></a></p><?php endif; ?>
      <?php if ($contactPhone !== ''): ?><p>Phone: <?= h($contactPhone) ?></p><?php endif; ?>
      <?php if ($contactEmail === '' && $contactPhone === ''): ?><p>Contact the store using the details in the page footer.</p><?php endif; ?>
    </section>
  </article>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
