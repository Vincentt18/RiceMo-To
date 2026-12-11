      </div>
    </div>
    <button class="admin-sidebar-scrim" type="button" aria-label="Close workspace navigation" data-admin-menu-close></button>
  </div>
  <div class="admin-toast-stack" data-admin-toast-stack aria-live="polite" aria-relevant="additions"></div>
  <?php require __DIR__ . '/signout-dialog.php'; ?>
  <script src="/assets/js/admin-layout.js?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/js/admin-layout.js') ?>" defer></script>
</body>
</html>
