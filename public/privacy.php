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
      <p class="legal-version">Version <?= h(PRIVACY_NOTICE_VERSION) ?> · Updated December 15, 2026</p>
    </header>

    <section>
      <h2>Who we are</h2>
      <p>Rice Mo’To is a restaurant that takes orders for delivery, pickup and dine-in through this website. Rice Mo’To decides how the information described here is used and is responsible for it under the Data Privacy Act of 2012 (Republic Act No. 10173). Rice Mo’To is the registered business name. For any privacy question or request, use the contact details at the end of this notice.</p>
    </section>

    <section>
      <h2>Information we collect</h2>
      <ul>
        <li><strong>Your account:</strong> your name, email address, mobile number and a securely hashed password. We never store your password in readable form. Before you can sign in, we confirm your email address with a one-time code.</li>
        <li><strong>Continue with Google:</strong> if you sign in with Google, Google shares your name, email address and an account ID with us. We don’t receive your Google password, contacts or anything else in your Google account. A Google account doesn’t need a password here.</li>
        <li><strong>Your orders:</strong> the items and options you choose, order type (delivery, pickup or dine-in), the name and phone number for the order, notes, any promo code, prices, delivery fee and total, payment method and payment status, and each change of status with its time.</li>
        <li><strong>Table orders:</strong> if you order by scanning the QR code on your table, the name you enter, your table, and when the table’s bill was opened and paid. You don’t need an account, and we don’t ask for your phone number or email address.</li>
        <li><strong>Delivery details:</strong> your delivery address, the map pin you place or confirm, the distance and route used to work out your delivery fee and arrival time, and the rider assigned to your order.</li>
        <li><strong>Proof of delivery:</strong> when a rider hands over a delivery, they take a photo as proof that it was delivered. The photo may show the order, the place it was left or the person who received it. The photo is deleted automatically 90 days after the delivery. For cash orders we also record that the rider handed the cash over to the store.</li>
        <li><strong>Online payments:</strong> if you pay online, PayMongo handles the payment (see <em>Who we share information with</em>). We never see or store your card number, GCash or Maya login, or PIN. We receive the payment status, amount and PayMongo’s reference for the payment, and for refunds the same details of the refund.</li>
        <li><strong>Ratings:</strong> the stars and any comment you give a completed order. Ratings are seen by the store’s team and are not shown publicly.</li>
        <li><strong>Your settings and agreements:</strong> whether you want order update emails, and a record each time you accept this notice and the Terms (the versions, the time, and whether it was at sign-up, at checkout or for a table order).</li>
        <li><strong>Security records:</strong> a log of important account and order actions; failed sign-in attempts and request counts, stored only as scrambled (hashed) versions of the email and IP address so they can’t be read back; and technical error logs.</li>
      </ul>
      <p>The help chat on this site answers from the menu, store hours, delivery rates and, if you are signed in, your own orders. It does not save what you type and does not use an outside AI service.</p>
    </section>

    <section>
      <h2>Information kept on your device</h2>
      <ul>
        <li>A sign-in cookie that keeps you signed in and protects forms. It is needed for the site to work. You are signed out after 30 minutes without activity.</li>
        <li>Your cart, kept in your browser until you close it, and your choices for order alerts and sounds.</li>
        <li>If you order from a table, a cookie that recognises your phone for 12 hours, so the page can show your orders and, once our staff have accepted one of your orders, send your next orders at that table straight to the kitchen. We save only a scrambled (hashed) version of it with your orders. Your name and the meals you choose are kept in your browser until you close the page.</li>
        <li>If you install the site as an app, copies of its pictures and styles so it opens quickly.</li>
        <li>Your location, only if you tap <em>Use my location</em> and allow it. It is used to place your map pin or check whether we deliver to you, and is only saved as part of an order you place.</li>
      </ul>
      <p>We don’t use advertising or analytics trackers, and we don’t sell your information.</p>
    </section>

    <section>
      <h2>How we use it, and why we may</h2>
      <ul>
        <li><strong>To take and deliver your orders</strong>: checking prices and stock, working out delivery fees, preparing and delivering your food, taking payment, handling cancellations and refunds, and showing your order history. We need this information to provide what you order.</li>
        <li><strong>To run your account</strong>: verifying your email, signing you in, resetting your password and letting you update your details.</li>
        <li><strong>To keep you updated</strong>: emails when your order is confirmed, ready, on the way, delivered or cancelled by the store. You can turn these off on your Profile page. Account emails, such as verification and password reset codes, are always sent.</li>
        <li><strong>To protect the service</strong>: limiting repeated sign-in attempts and abusive requests, investigating problems and keeping records of important actions. These are our legitimate interests in keeping the site safe and working.</li>
        <li><strong>To improve our food and service</strong>: reading ratings and looking at order totals and trends.</li>
        <li><strong>To meet legal duties</strong>: keeping sales and payment records that tax and accounting rules require, and answering lawful requests from authorities.</li>
      </ul>
    </section>

    <section>
      <h2>Who we share information with</h2>
      <p>Only what each one needs:</p>
      <ul>
        <li><strong>Our team:</strong> kitchen staff see your order; the rider delivering it sees your name, phone number, address, map pin and notes so they can reach you; the owner and administrators see orders, ratings and delivery photos, and a rider can also see the photos they took. For table orders, kitchen and counter staff see your name, your table and your order.</li>
        <li><strong>PayMongo</strong> (online payments, if you choose to pay online): your name, email address, mobile number, the order number and the amount. PayMongo processes the payment, sends you a receipt and handles refunds under its own privacy policy.</li>
        <li><strong>Google</strong>, if you use <em>Continue with Google</em>.</li>
        <li><strong>Our email provider</strong>, which sends verification codes, password resets and order emails to your address.</li>
        <li><strong>Our hosting provider</strong>, which stores the website and its database.</li>
        <li><strong>Map and address services:</strong> OpenStreetMap’s Nominatim service turns addresses and map pins into each other. Your browser sends it your map pin (to fill in the address) or the area you type (to check whether we deliver there), and our server sends it your delivery address (to check that it matches your pin). To work out the delivery route and fee, our server sends the store’s and your pin’s map coordinates to OpenRouteService or OSRM. None of these receive your name, phone or email. Map images are loaded by your browser from OpenStreetMap or MapTiler.</li>
        <li><strong>Authorities</strong>, when the law requires it.</li>
      </ul>
      <p>The site’s fonts and page code are served from our own website, not from outside services. Each service above also receives your device’s IP address when your browser or our server contacts it. Some of them store or process information outside the Philippines; we use them only for the purposes above.</p>
    </section>

    <section>
      <h2>How long we keep it</h2>
      <ul>
        <li>Your account, until you ask us to close it.</li>
        <li>Orders, payments and refunds, including the record of who delivered an order and when the cash was handed over: 5 years from the order, the period Philippine tax rules require us to keep sales records. This applies even if you close your account.</li>
        <li>Delivery proof photos: 90 days from the delivery, long enough to look into a question about it. They are then deleted automatically.</li>
        <li>Email verification and password reset codes expire after 15 minutes. Failed sign-in records are deleted after one day, and request counts after a short time.</li>
      </ul>
      <p>When information is no longer needed, we delete it or remove what identifies you.</p>
    </section>

    <section>
      <h2>Your rights and choices</h2>
      <p>Under the Data Privacy Act you have the right to be informed, to access your information, to have it corrected, to object to its use, to have it blocked or deleted, to get a copy you can take elsewhere, and to be compensated for damage caused by its misuse.</p>
      <ul>
        <li>You can change your name, phone number and password, and turn order emails on or off, on your <a href="/profile.php">Profile</a> page.</li>
        <li>For a copy of your information, to correct something else, or to close your account and delete your information, contact us using the details below. We may keep records the law requires us to keep, and will tell you if we do.</li>
        <li>If you ordered from a table without an account, give us your order number (shown on the page after you order) and the name you used, so we can find your information.</li>
        <li>If you think we have mishandled your information, please tell us first so we can fix it. You may also complain to the National Privacy Commission (<a href="https://privacy.gov.ph" target="_blank" rel="noopener">privacy.gov.ph</a>).</li>
      </ul>
    </section>

    <section>
      <h2>Keeping information safe</h2>
      <p>We protect your information with hashed passwords, encrypted connections where the site uses https, sign-in limits, access that depends on each team member’s role, and security monitoring. Delivery photos are stored outside the public website, and only administrators and the rider who took the photo can open them. No online service can promise perfect security: keep your sign-in details private and tell us straight away if you think your account is being misused. If a breach puts your information at real risk, we will tell you and the National Privacy Commission as the law requires.</p>
    </section>

    <section>
      <h2>Changes to this notice</h2>
      <p>When we change how we handle information, we will update this notice and its version and date above. Each time you sign up or place an order, we record which version you accepted.</p>
    </section>

    <section id="privacy-contact">
      <h2>Contact</h2>
      <p>For privacy questions and requests:</p>
      <?php if ($contactEmail !== ''): ?><p>Email: <a href="mailto:<?= h($contactEmail) ?>"><?= h($contactEmail) ?></a></p><?php endif; ?>
      <?php if ($contactPhone !== ''): ?><p>Phone: <?= h($contactPhone) ?></p><?php endif; ?>
      <?php if ($contactEmail === '' && $contactPhone === ''): ?><p>Contact the store using the details in the page footer.</p><?php endif; ?>
    </section>
  </article>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
