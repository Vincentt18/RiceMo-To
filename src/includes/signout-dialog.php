<dialog class="signout-dialog" data-signout-dialog aria-labelledby="signout-dialog-title" aria-describedby="signout-dialog-message">
  <div class="signout-dialog-content">
    <span class="signout-dialog-icon" aria-hidden="true">
      <svg viewBox="0 0 24 24"><path d="M10 17l5-5-5-5M15 12H3"></path><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"></path></svg>
    </span>
    <h2 id="signout-dialog-title">Sign out?</h2>
    <p id="signout-dialog-message">You’ll need to sign in again to access your account.</p>
    <div class="signout-dialog-actions">
      <button class="signout-dialog-cancel" type="button" data-signout-cancel autofocus>Stay signed in</button>
      <button class="signout-dialog-confirm" type="button" data-signout-confirm>Sign out</button>
    </div>
  </div>
</dialog>
<script src="<?= h(asset_url('/assets/js/signout-dialog.js')) ?>" defer></script>
