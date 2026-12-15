// QR table ordering page (table.php). A diner picks meals (with extras and spice where the dish
// allows), enters a name and sends the order to /api/table/order.php. "Your orders" shows what
// this phone sent and how far along it is (/api/table/status.php), refreshed while the page is open.
// The cart and name are kept in this browser tab (sessionStorage) until it is closed, so a reload
// doesn’t lose them.
import { postJson, getJson } from '/assets/js/shared/api.js';
import { peso } from '/assets/js/shared/format.js';
import { escapeHtml } from '/assets/js/shared/html.js';

const configNode = document.getElementById('table-order-config');
const config = configNode ? JSON.parse(configNode.textContent || '{}') : null;
const page = document.querySelector('[data-table-page]');

if (config && page) {
  const CART_KEY = `riceMotoTableCart:${config.code}`;
  const NAME_KEY = 'riceMotoTableName';
  const POLL_MS = 15000;
  const MAX_LINES = 40;

  const customize = document.querySelector('[data-table-customize]');
  const customizeForm = document.querySelector('[data-table-customize-form]');
  const cartDialog = document.querySelector('[data-table-cart]');
  const sendForm = document.querySelector('[data-table-send-form]');
  const message = document.querySelector('[data-table-message]');
  const sendButton = document.querySelector('[data-table-send]');
  const nameInput = document.getElementById('table-name');
  const notesInput = document.getElementById('table-notes');
  const legalInput = document.getElementById('table-legal');
  const quantityInput = document.getElementById('table-quantity');
  const spiceSelect = document.getElementById('table-spice');
  const extraBoxes = [...document.querySelectorAll('[data-table-extras] input[type="checkbox"]')];

  const read = (key, fallback) => {
    try { return JSON.parse(sessionStorage.getItem(key) || '') ?? fallback; } catch { return fallback; }
  };
  const write = (key, value) => {
    try { sessionStorage.setItem(key, JSON.stringify(value)); } catch { /* storage blocked: the cart lasts until the page is reloaded */ }
  };

  /** Lines: { key, id, name, quantity, unitPrice, addons: [{id, name}], spice } */
  let cart = Array.isArray(read(CART_KEY, [])) ? read(CART_KEY, []) : [];
  let current = null;
  nameInput.value = String(read(NAME_KEY, '') || '');

  const unitPrice = (item, addons) => Number(item.price) + addons.reduce((sum, addon) => sum + Number(addon.price), 0);
  const cartTotal = () => cart.reduce((sum, line) => sum + line.unitPrice * line.quantity, 0);
  const cartCount = () => cart.reduce((sum, line) => sum + line.quantity, 0);

  function saveCart() {
    write(CART_KEY, cart);
    renderCart();
  }

  function renderCart() {
    const bar = document.querySelector('[data-table-bar]');
    bar.hidden = cart.length === 0;
    document.querySelector('[data-table-bar-count]').textContent = `${cartCount()} item${cartCount() === 1 ? '' : 's'}`;
    document.querySelector('[data-table-bar-total]').textContent = peso(cartTotal());
    document.querySelector('[data-table-cart-total]').textContent = peso(cartTotal());
    document.querySelector('[data-table-lines]').innerHTML = cart.length
      ? cart.map((line) => {
        const extras = [...line.addons.map((addon) => addon.name), line.spice !== 'regular' ? line.spice.replace('-', ' ') : ''].filter(Boolean);
        return `<li><span>${line.quantity} × ${escapeHtml(line.name)}${extras.length ? `<small>+ ${escapeHtml(extras.join(', '))}</small>` : ''}</span>
          <span>${peso(line.unitPrice * line.quantity)}<br><button type="button" class="table-order-remove" data-remove="${escapeHtml(line.key)}">Remove</button></span></li>`;
      }).join('')
      : '<li>Your order is empty.</li>';
  }

  function chosenAddons() {
    return extraBoxes.filter((box) => box.checked).map((box) => ({ id: Number(box.value), name: box.dataset.addonName, price: box.dataset.addonPrice }));
  }

  function updateCustomizePrice() {
    if (!current) return;
    const quantity = Math.max(1, Math.min(20, Number(quantityInput.value) || 1));
    document.querySelector('[data-table-customize-price]').textContent = peso(unitPrice(current, current.extras ? chosenAddons() : []) * quantity);
  }

  page.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-table-add]') : null;
    if (!button) return;
    current = JSON.parse(button.dataset.tableAdd);
    document.querySelector('[data-table-customize-title]').textContent = current.name;
    document.querySelector('[data-table-extras]').hidden = !current.extras;
    document.querySelector('[data-table-spice-field]').hidden = !current.spice;
    extraBoxes.forEach((box) => { box.checked = false; });
    spiceSelect.value = 'regular';
    quantityInput.value = '1';
    updateCustomizePrice();
    customize.showModal();
  });
  customizeForm.addEventListener('change', updateCustomizePrice);
  quantityInput.addEventListener('input', updateCustomizePrice);

  customizeForm.addEventListener('submit', (event) => {
    if (event.submitter?.value !== 'add' || !current) return;
    const addons = current.extras ? chosenAddons() : [];
    const spice = current.spice ? spiceSelect.value : 'regular';
    const quantity = Math.max(1, Math.min(20, Number(quantityInput.value) || 1));
    const key = `${current.id}|${addons.map((addon) => addon.id).sort((a, b) => a - b).join(',')}|${spice}`;
    const same = cart.find((line) => line.key === key);
    if (same) {
      same.quantity = Math.min(50, same.quantity + quantity);
    } else if (cart.length < MAX_LINES) {
      cart.push({ key, id: current.id, name: current.name, quantity, unitPrice: unitPrice(current, addons), addons: addons.map(({ id, name }) => ({ id, name })), spice });
    }
    current = null;
    saveCart();
  });

  document.querySelectorAll('[data-table-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => button.closest('dialog')?.close());
  });
  document.querySelector('[data-table-cart-open]').addEventListener('click', () => {
    message.textContent = '';
    message.classList.remove('is-success');
    renderCart();
    cartDialog.showModal();
  });
  document.querySelector('[data-table-lines]').addEventListener('click', (event) => {
    const key = event.target instanceof Element ? event.target.closest('[data-remove]')?.dataset.remove : null;
    if (!key) return;
    cart = cart.filter((line) => line.key !== key);
    saveCart();
    if (!cart.length) cartDialog.close();
  });

  sendForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    message.classList.remove('is-success');
    const name = nameInput.value.trim();
    if (!cart.length) { message.textContent = 'Add at least one meal.'; return; }
    if (!name) { message.textContent = 'Enter your name so we know whose food it is.'; nameInput.focus(); return; }
    if (!legalInput.checked) { message.textContent = 'Please accept the Privacy Notice and Terms to send your order.'; legalInput.focus(); return; }
    write(NAME_KEY, name);
    sendButton.disabled = true;
    message.textContent = 'Sending…';
    try {
      const result = await postJson('/api/table/order.php', {
        t: config.code,
        customer_name: name,
        notes: notesInput.value.trim(),
        accept_legal: true,
        items: cart.map((line) => ({ id: line.id, quantity: line.quantity, addons: line.addons.map((addon) => addon.id), spice: line.spice })),
      }, config.csrf, { fallbackError: 'Could not send your order. Please try again or order at the counter.' });
      cart = [];
      notesInput.value = '';
      saveCart();
      message.classList.add('is-success');
      message.textContent = result.status === 'pending'
        ? `Order ${result.order_number} sent. A staff member will check it shortly.`
        : `Order ${result.order_number} sent to the kitchen.`;
      window.setTimeout(() => cartDialog.close(), 1800);
      refreshStatus();
    } catch (error) {
      message.textContent = error.message;
      if (error.field === 'customer_name') nameInput.focus();
    } finally {
      sendButton.disabled = false;
    }
  });

  // Your orders: what this phone sent and where it is now.
  const yours = document.querySelector('[data-table-yours]');
  let pollTimer = 0;
  async function refreshStatus() {
    window.clearTimeout(pollTimer);
    try {
      const data = await getJson(`/api/table/status.php?t=${encodeURIComponent(config.code)}`);
      yours.hidden = data.orders.length === 0;
      document.querySelector('[data-table-yours-list]').innerHTML = data.orders.map((order) => {
        const tone = order.status === 'cancelled' ? ' is-cancelled' : (['ready', 'completed'].includes(order.status) ? ' is-done' : '');
        return `<li><span><b>${escapeHtml(order.order_number)}</b> · ${escapeHtml(order.placed_at)} · ${peso(order.total)}</span>
          <span class="table-order-status${tone}">${escapeHtml(order.status_text)}</span>
          <small>${escapeHtml(order.summary)}</small></li>`;
      }).join('');
      document.querySelector('[data-table-bill]').textContent = peso(data.bill_total);
      // Keep checking while something is still on its way.
      if (data.orders.some((order) => !['completed', 'cancelled'].includes(order.status)) && !document.hidden) {
        pollTimer = window.setTimeout(refreshStatus, POLL_MS);
      }
    } catch {
      pollTimer = window.setTimeout(refreshStatus, POLL_MS * 2);
    }
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshStatus(); });

  renderCart();
  refreshStatus();
}
