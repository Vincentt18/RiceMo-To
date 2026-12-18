<div class="cart-added-notice" data-cart-added role="status" aria-live="polite" hidden></div>
<?php // Phones only (cart-dialog.css), once the cart has something in it (app.js), and only where people
// shop: the menu and My orders (Order again). Not on sign-in, account, legal or checkout pages.
if (in_array((string)($_SERVER['SCRIPT_NAME'] ?? ''), ['/index.php', '/customer/orders.php'], true)): ?>
<div class="cart-bar" data-cart-bar hidden>
  <button class="cart-bar-summary" type="button" data-cart-bar-open aria-label="View cart">
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 4h2l2.4 10.2a1 1 0 0 0 1 .8h8.9a1 1 0 0 0 1-.8L20 7H6.2"/><circle cx="9.5" cy="19" r="1.5"/><circle cx="17" cy="19" r="1.5"/></svg>
    <span class="cart-bar-text"><span data-cart-bar-count>0 items</span><b data-cart-bar-total>₱0.00</b></span>
  </button>
  <a class="cart-bar-checkout" href="/customer/checkout.php">Checkout <span aria-hidden="true">→</span></a>
</div>
<?php endif; ?>
<div class="cart-scrim" data-cart-scrim></div>
<aside class="cart-drawer is-empty" data-cart-drawer role="dialog" aria-modal="true" aria-labelledby="cart-title" aria-hidden="true">
  <div class="flex items-center justify-between border-b border-zinc-200 p-5" data-cart-header><div><p class="text-xs font-bold uppercase tracking-widest text-amber-700">Ready when you are</p><h2 id="cart-title" class="mt-1 font-display text-2xl font-extrabold">Your cart <span class="cart-header-count" data-cart-item-count>0 items</span></h2></div><button class="rounded-full border border-zinc-200 px-3 py-1 text-xl" type="button" data-cart-close aria-label="Close cart">×</button></div>
  <div class="flex-1 overflow-y-auto p-5" data-cart-lines>
    <div class="cart-empty-state">
      <svg viewBox="0 0 48 48" aria-hidden="true" focusable="false">
        <path d="M12 25h24l-3 13H15l-3-13Z"></path>
        <path d="M8 22h32M18 17c-2-2 2-4 0-7m7 7c-2-2 2-4 0-7m7 7c-2-2 2-4 0-7"></path>
      </svg>
      <p>Your cart is waiting for something delicious.</p>
      <a class="cart-empty-browse" href="/index.php#menu">Browse the menu</a>
    </div>
  </div>
  <div class="border-t border-zinc-200 p-5" data-cart-footer>
    <dl class="cart-summary">
      <div><dt>Subtotal</dt><dd data-cart-total>₱0.00</dd></div>
      <div><dt>Delivery fee</dt><dd data-cart-delivery-fee>Calculated at checkout</dd></div>
      <div class="cart-summary-total"><dt>Total</dt><dd data-cart-grand-total>₱0.00</dd></div>
    </dl>
    <a class="primary-button w-full" href="/customer/checkout.php" data-cart-checkout hidden>Continue to checkout →</a>
    <a class="cart-drawer-browse mt-3 block text-center text-sm font-semibold text-zinc-500" href="/index.php#menu">Keep browsing</a>
  </div>
</aside>
<dialog class="cart-empty-dialog" data-cart-empty-dialog aria-labelledby="cart-empty-title" aria-describedby="cart-empty-message">
  <h2 id="cart-empty-title">Your cart is empty</h2>
  <p id="cart-empty-message">Add at least one item before continuing to checkout.</p>
  <div class="cart-empty-actions">
    <button class="cart-empty-close" type="button" data-cart-empty-close autofocus>Close</button>
    <a class="cart-empty-browse" href="/index.php#menu">Browse menu</a>
  </div>
</dialog>
