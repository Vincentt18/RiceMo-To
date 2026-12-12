<?php
$footerSettings = ['address' => '', 'contact_phone' => '', 'contact_email' => '', 'business_hours' => ''];
try {
    $footerRow = db()->query('SELECT address, contact_phone, contact_email, business_hours FROM store_settings WHERE id=1')->fetch();
    if (is_array($footerRow)) {
        $footerSettings = array_merge($footerSettings, array_map(static fn($value): string => (string)$value, $footerRow));
    }
} catch (Throwable $e) {
    error_log('Unable to load footer store settings: ' . $e);
}
$footerPhone = trim((string)$footerSettings['contact_phone']);
$footerPhoneHref = preg_replace('/[^0-9+]/', '', $footerPhone);
?>
<footer class="site-footer" id="visit">
  <div class="footer-main mx-auto grid max-w-7xl gap-8 px-5 py-12 md:grid-cols-3 lg:px-8">
    <div>
      <a class="brand footer-brand text-white" href="/index.php">
        <img class="brand-mark brand-seal-image" src="/assets/images/rice-moto-seal.png" alt="" aria-hidden="true">
        <span class="footer-brand-name"><span>Rice</span><b>Mo’To</b></span>
      </a>
      <p class="mt-4 max-w-sm text-sm text-zinc-400">Rice meals with a little extra joy. Freshly cooked, packed with flavor, and ready when you are.</p>
    </div>
    <div class="footer-column">
      <h3>Come say hi</h3>
      <address><?= h($footerSettings['address']) ?></address>
      <?php if (trim((string)$footerSettings['business_hours']) !== ''): ?><p><?= h($footerSettings['business_hours']) ?></p><?php endif; ?>
    </div>
    <div class="footer-column footer-contact">
      <h3>Need a hand?</h3>
      <?php if ($footerPhone !== '' && $footerPhoneHref !== ''): ?><p><a href="tel:<?= h($footerPhoneHref) ?>"><?= h($footerPhone) ?></a></p><?php endif; ?>
      <?php if (trim((string)$footerSettings['contact_email']) !== ''): ?><p><a href="mailto:<?= h($footerSettings['contact_email']) ?>"><?= h($footerSettings['contact_email']) ?></a></p><?php endif; ?>
    </div>
  </div>
  <div class="footer-copyright border-t border-white/10">
    <span>© <?= date('Y') ?> Rice Mo’To. Made fresh, served warm.</span>
    <nav class="footer-legal-links" aria-label="Legal">
      <a href="/privacy.php">Privacy Notice</a>
      <a href="/terms.php">Terms</a>
      <button class="footer-install-button" type="button" data-pwa-install hidden>Install the app</button>
    </nav>
  </div>
</footer>
<?php require __DIR__ . '/cart-drawer.php'; ?>
<?php require __DIR__ . '/chatbot-widget.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/gsap@3.12.5/dist/gsap.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/gsap@3.12.5/dist/ScrollTrigger.min.js"></script>
<script src="<?= h(asset_url('/assets/js/animations.js')) ?>"></script>
<script src="<?= h(asset_url('/assets/js/legal-dialog.js')) ?>" defer></script>
<script src="/assets/js/app.js?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/js/app.js') ?>"></script>
</body></html>
