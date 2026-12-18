// Kitchen board (staff/kitchen-board.php): orders in New / Preparing / Ready columns, refreshed
// every 20 seconds, with a sound alert for new orders.
//
// Sound alerts:
// - A "ding-dong" ×3 when a new order the kitchen can act on arrives (an online order counts once
//   it is paid: unpaid online orders can't be started).
// - A reminder "ding-dong" every minute while such an order has waited 2+ minutes in New.
// - Browsers keep sound off until someone taps the page; the Sound button then says
//   "Turn on sound" until it is tapped. Mute is remembered on this device.
// - The board keeps checking once a minute in a background tab, so alerts still sound.
//
// Sold out (sold-out.js): the "Sold out" button opens a list of dishes to mark sold out or back on sale.
// Printing: each card has Print ticket / Print slip (assets/js/print-order.js, loaded by the page).
// Auto-print (auto-print.js): prints each newly confirmed order's ticket on devices that turned it on.
import { escapeHtml as esc } from '../shared/html.js';
import { parseServerDate } from '../shared/format.js';
import { postJson, getJson } from '../shared/api.js';
import { createAlertSound } from '../shared/alert-sound.js';
import { createSoldOutPanel } from './sold-out.js';
import { createAutoPrint } from './auto-print.js';

const REFRESH_MS = 20000;
const HIDDEN_REFRESH_MS = 60000;
const REMINDER_AFTER_MS = 2 * 60000;
const REMINDER_EVERY_MS = 60000;
const SOLD_OUT_REFRESH_MS = 60000;

const config = window.RiceMotoKitchen;
const columns = [...document.querySelectorAll('[data-order-column]')];
if (config && columns.length) init(config, columns);

function init(config, columns) {
  const counts = new Map([...document.querySelectorAll('[data-count]')].map((element) => [element.dataset.count, element]));
  const updatedLabel = document.querySelector('[data-kitchen-updated]');
  const soundButton = document.querySelector('[data-kitchen-mute]');
  const largeButton = document.querySelector('[data-kitchen-large]');
  const kitchenWorkspace = document.querySelector('.admin-app');
  const pageTitle = document.title;
  const seenOrders = new Map();
  // Orders the kitchen can act on in New, and when the board first saw each one that way.
  const waitingSince = new Map();
  let hasLoaded = false;
  let lastLoadedAt = 0;
  let lastReminderAt = 0;
  let riders = config.riders || [];
  // Staff positions (StaffAccess): a cook doesn't hand orders over or take money; a cashier doesn't
  // cook. The server refuses those steps too; the board just doesn't offer them.
  const can = { counter: true, kitchen: true, ...(config.can || {}) };
  const stepAbility = { preparing: 'kitchen', ready: 'kitchen', completed: 'counter', out_for_delivery: 'counter' };
  // Sold-out dishes: the toolbar count follows changes made on other devices, about once a minute.
  const soldOutPanel = createSoldOutPanel({ csrf: config.csrf });
  const autoPrint = createAutoPrint({ csrf: config.csrf, button: document.querySelector('[data-kitchen-autoprint]') });
  let soldOutCheckedAt = Date.now();

  // ---- Sound ----
  const renderSound = (state) => {
    if (!soundButton) return;
    const label = { on: 'Mute sound', muted: 'Unmute sound', blocked: '🔔 Turn on sound', unsupported: 'Sound unavailable' }[state];
    soundButton.textContent = label;
    soundButton.setAttribute('aria-pressed', String(state === 'muted'));
    soundButton.classList.toggle('is-sound-blocked', state === 'blocked');
    soundButton.disabled = state === 'unsupported';
    soundButton.title = state === 'blocked' ? 'Your browser keeps sound off until you tap the page. Tap to hear new orders.' : '';
  };
  const sound = createAlertSound({ storageKey: 'riceMotoKitchenMuted', onChange: renderSound });
  renderSound(sound.state());
  soundButton?.addEventListener('click', () => {
    if (sound.state() === 'blocked' || sound.justUnlocked()) {
      sound.unlock();
      return;
    }
    const saved = sound.setMuted(!sound.isMuted());
    if (!saved) window.showAdminToast?.('The sound setting could not be saved on this device.', 'error');
  });

  /** In New and something the kitchen can start (not an online order still waiting for payment). */
  const isActionableNew = (order) => order.status === 'pending' && !(order.payment_method === 'online' && order.payment_status !== 'paid');

  const updateAlerts = (orders) => {
    const actionable = orders.filter(isActionableNew).map((order) => String(order.id));
    const arrived = actionable.filter((id) => !waitingSince.has(id));
    const now = Date.now();
    [...waitingSince.keys()].forEach((id) => { if (!actionable.includes(id)) waitingSince.delete(id); });
    arrived.forEach((id) => waitingSince.set(id, now));
    // No sound for orders already waiting when the board is opened.
    if (hasLoaded && arrived.length) {
      sound.play('newOrder');
      lastReminderAt = now;
    }
    document.title = actionable.length ? `(${actionable.length}) New · ${pageTitle}` : pageTitle;
  };

  const remindIfWaiting = () => {
    const now = Date.now();
    if (now - lastReminderAt < REMINDER_EVERY_MS) return;
    const oldest = Math.min(...waitingSince.values());
    if (Number.isFinite(oldest) && now - oldest >= REMINDER_AFTER_MS) {
      sound.play('reminder');
      lastReminderAt = now;
    }
  };

  // ---- Cards ----
  const orderTypeLabel = (type) => ({
    delivery: 'Delivery',
    takeout: 'Pickup',
    dine_in: 'Walk-in',
  }[type] || type);
  const orderTime = (value) => parseServerDate(value) || new Date(NaN);
  const elapsedLabel = (createdAt) => {
    const elapsedMinutes = Math.max(0, Math.floor((Date.now() - orderTime(createdAt).getTime()) / 60000));
    const hours = Math.floor(elapsedMinutes / 60);
    const minutes = elapsedMinutes % 60;
    return hours ? `${hours}h ${minutes}m` : `${minutes}m`;
  };
  const orderWaitClass = (createdAt) => {
    const elapsed = Date.now() - orderTime(createdAt).getTime();
    if (elapsed >= 20 * 60000) return 'is-late';
    if (elapsed >= 10 * 60000) return 'is-waiting';
    return '';
  };

  // One <option> per rider: workload for available riders (the list arrives least
  // busy first), and greyed-out entries for riders on a break. excludeId leaves out
  // the rider who already has the order (used when reassigning).
  function riderOptions(excludeId = null) {
    const list = riders.filter((rider) => Number(rider.id) !== Number(excludeId));
    const available = list.filter((rider) => rider.assignable !== false);
    const placeholder = available.length ? 'Select rider' : (list.length ? 'All riders on a break' : 'No other riders online');
    const loads = available.map((rider) => Number(rider.active_deliveries) || 0);
    const fewest = loads.length ? Math.min(...loads) : 0;
    const showHint = loads.length > 1 && Math.max(...loads) > fewest;
    return `<option value="">${placeholder}</option>${list.map((rider) => {
      const active = Number(rider.active_deliveries) || 0;
      if (rider.assignable === false) {
        const minutes = Math.max(1, Math.ceil((Number(rider.break_seconds_left) || 0) / 60));
        return `<option value="" disabled>${esc(rider.name)} · on break (${minutes} min left)</option>`;
      }
      const load = active === 0 ? 'free' : `${active} active ${active === 1 ? 'delivery' : 'deliveries'}`;
      const hint = showHint && active === fewest ? ' ★ least busy' : '';
      return `<option value="${Number(rider.id)}">${esc(rider.name)} · ${load}${hint}</option>`;
    }).join('')}`;
  }

  function actionFor(order) {
    if (order.status === 'out_for_delivery' && !can.counter) {
      return `<p class="kitchen-dispatch-note">With ${order.rider_name ? esc(order.rider_name) : 'no rider'} · awaiting proof of delivery</p>`;
    }
    if (order.status === 'out_for_delivery') {
      // Hand the delivery to someone else (for example, the rider's bike broke down).
      return `<p class="kitchen-dispatch-note">With ${order.rider_name ? esc(order.rider_name) : 'no rider'} · awaiting proof of delivery</p>
        <details class="kitchen-reassign" data-reassign-for="${order.id}">
          <summary>Reassign rider</summary>
          <label class="kitchen-rider-select">New rider<select data-rider-for="${order.id}" aria-label="New rider for order ${esc(order.order_number)}">${riderOptions(order.rider_id)}</select></label>
          <button class="kitchen-order-action is-secondary" type="button" data-advance="${order.id}" data-next="out_for_delivery" data-reassign>Reassign</button>
        </details>`;
    }
    const next = { pending: 'confirmed', confirmed: 'preparing', preparing: 'ready', ready: order.order_type === 'delivery' ? 'out_for_delivery' : 'completed' }[order.status];
    if (!next) return '';
    if (stepAbility[next] && !can[stepAbility[next]]) {
      return `<p class="kitchen-dispatch-note">${stepAbility[next] === 'kitchen' ? 'The kitchen moves this order on.' : 'The counter hands this order over.'}</p>`;
    }
    const label = { confirmed: 'Start', preparing: 'Start preparing', ready: 'Mark ready', out_for_delivery: 'Dispatch', completed: 'Complete order' }[next];
    const riderPick = next === 'out_for_delivery'
      ? `<label class="kitchen-rider-select">Assign rider<select data-rider-for="${order.id}" aria-label="Assign rider for order ${esc(order.order_number)}">${riderOptions()}</select></label>` : '';
    return `${riderPick}<button class="kitchen-order-action" type="button" data-advance="${order.id}" data-next="${next}">${label}</button>`;
  }

  // "CASH", "ONLINE · PAID" or "ONLINE · AWAITING PAYMENT" (online orders can't be confirmed until paid).
  function paymentText(order) {
    // A QR table order is paid with the rest of the table's bill at the counter.
    if (order.table_label && order.payment_status !== 'paid') return 'TABLE BILL · PAY AT COUNTER';
    if (order.payment_method === 'cod' && order.paid_via === 'gcash') return 'GCASH · PAID';
    if (order.payment_method === 'cod') return order.payment_status === 'paid' ? 'CASH · PAID' : 'CASH';
    if (order.payment_method === 'online') return order.payment_status === 'paid' ? 'ONLINE · PAID' : order.payment_status === 'refunded' ? 'ONLINE · REFUNDED' : 'ONLINE · AWAITING PAYMENT';
    return String(order.payment_method || '').toUpperCase();
  }

  function card(order, isNew) {
    const items = (order.items || []).map((item) => {
      let options = [];
      try {
        options = JSON.parse(item.options_json || '[]');
        if (!Array.isArray(options)) options = [];
      } catch (error) {
        console.warn('Invalid item options for kitchen order.', error);
      }
      const detail = options.map((option) => option.name || option.spice?.replaceAll('-', ' ')).filter(Boolean).join(', ');
      return `<li><b>${Number(item.quantity)} ×</b> ${esc(item.item_name)}${detail ? `<small>${esc(detail)}</small>` : ''}</li>`;
    }).join('');
    const arrivalClass = isNew ? ' is-new-arrival' : '';
    const waitClass = orderWaitClass(order.created_at);
    return `<article class="kitchen-order-card ${waitClass}${arrivalClass}" data-order-card="${order.id}">
      <header class="kitchen-order-card-head">
        <div><p class="kitchen-order-number">${esc(order.order_number)}</p><h3>${esc(order.customer_name || 'Guest')}</h3></div>
        ${order.table_label ? `<span class="kitchen-order-type kitchen-table-badge">Table ${esc(order.table_label)}</span>` : `<span class="kitchen-order-type">${esc(orderTypeLabel(order.order_type))}</span>`}
      </header>
      <p class="kitchen-order-meta"><time>${orderTime(order.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</time><span>·</span><span class="kitchen-order-timer" data-order-timer data-created-at="${esc(order.created_at)}" aria-label="Order wait time">${elapsedLabel(order.created_at)}</span></p>
      <ul class="kitchen-order-items">${items || '<li>Items unavailable</li>'}</ul>
      ${order.delivery_address ? `<p class="kitchen-order-address">${esc(order.delivery_address)}</p>` : ''}
      ${order.rider_name ? `<p class="kitchen-order-rider">Rider: ${esc(order.rider_name)}</p>` : ''}
      <div class="kitchen-order-footer"><span>₱${Number(order.total).toFixed(2)}</span><span>${esc(paymentText(order))}</span></div>
      <div class="kitchen-order-controls">${actionFor(order)}</div>
      <div class="kitchen-print-actions">
        <button type="button" class="kitchen-print-button" data-print-order="${esc(order.order_number)}" data-print-copy="kitchen" aria-label="Print kitchen ticket for order ${esc(order.order_number)}">Print ticket</button>
        ${can.counter ? `<button type="button" class="kitchen-print-button" data-print-order="${esc(order.order_number)}" data-print-copy="slip" aria-label="Print order slip for order ${esc(order.order_number)}">Print slip</button>` : ''}
      </div>
    </article>`;
  }

  function updateTimers() {
    document.querySelectorAll('[data-order-timer]').forEach((timer) => {
      const createdAt = timer.dataset.createdAt;
      timer.textContent = elapsedLabel(createdAt);
      const cardElement = timer.closest('[data-order-card]');
      cardElement?.classList.remove('is-waiting', 'is-late');
      const waitClass = orderWaitClass(createdAt);
      if (waitClass) cardElement?.classList.add(waitClass);
    });
  }

  // ---- Loading ----
  async function loadOrders() {
    try {
      const data = await getJson('/api/orders/list.php', { fallbackError: 'Could not load orders' });
      if (!Array.isArray(data.orders)) throw new Error('The orders response was invalid.');
      lastLoadedAt = Date.now();
      updateAlerts(data.orders);
      autoPrint.handle(data.orders, data.server_time);
      if (Array.isArray(data.riders)) riders = data.riders;
      // Keep any rider already picked in a dropdown, as long as that rider is still online.
      const pickedRiders = new Map([...document.querySelectorAll('[data-rider-for]')]
        .filter((select) => select.value)
        .map((select) => [select.dataset.riderFor, select.value]));
      const openReassign = new Set([...document.querySelectorAll('[data-reassign-for][open]')].map((panel) => panel.dataset.reassignFor));
      columns.forEach((column) => {
        const status = column.dataset.orderColumn;
        const group = status === 'pending' ? ['pending'] : status === 'preparing' ? ['confirmed', 'preparing'] : ['ready', 'out_for_delivery'];
        const orders = data.orders.filter((order) => group.includes(order.status));
        const count = counts.get(status);
        if (count) count.textContent = String(orders.length);
        column.innerHTML = orders.length
          ? orders.map((order) => card(order, hasLoaded && !seenOrders.has(String(order.id)) && order.status === 'pending')).join('')
          : `<div class="kitchen-empty-state"><span aria-hidden="true">✓</span><b>All clear</b><p>No ${status === 'pending' ? 'new' : status === 'preparing' ? 'preparing' : 'ready'} orders right now.</p></div>`;
      });
      openReassign.forEach((orderId) => document.querySelector(`[data-reassign-for="${CSS.escape(orderId)}"]`)?.setAttribute('open', ''));
      pickedRiders.forEach((riderId, orderId) => {
        const select = document.querySelector(`[data-rider-for="${CSS.escape(orderId)}"]`);
        if (select && [...select.options].some((option) => option.value === riderId)) select.value = riderId;
      });
      seenOrders.clear();
      data.orders.forEach((order) => seenOrders.set(String(order.id), order.status));
      hasLoaded = true;
      if (updatedLabel) updatedLabel.textContent = `Updated ${new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })}`;
      updateTimers();
    } catch (error) {
      if (updatedLabel) updatedLabel.textContent = 'Connection issue';
      columns.forEach((column) => { column.innerHTML = `<p role="alert" class="kitchen-error-state">${esc(error.message)}</p>`; });
    }
  }

  let refreshing = false;
  async function refresh() {
    if (refreshing) return;
    refreshing = true;
    try {
      await loadOrders();
      if (Date.now() - soldOutCheckedAt >= SOLD_OUT_REFRESH_MS) {
        soldOutCheckedAt = Date.now();
        soldOutPanel.refresh();
      }
    } finally {
      refreshing = false;
    }
  }

  // ---- Buttons ----
  document.addEventListener('click', async (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const button = target?.closest('[data-advance]');
    if (!button) return;
    const data = { order_id: Number(button.dataset.advance), status: button.dataset.next };
    if (data.status === 'out_for_delivery') {
      const riderSelect = document.querySelector(`[data-rider-for="${data.order_id}"]`);
      if (!riderSelect?.value) {
        riderSelect?.focus();
        return;
      }
      data.rider_id = Number(riderSelect.value);
    }
    button.disabled = true;
    button.textContent = 'Updating…';
    try {
      const result = await postJson('/api/orders/update-status.php', data, config.csrf, { fallbackError: 'Update failed' });
      const reassigned = button.hasAttribute('data-reassign');
      await refresh();
      if (reassigned) window.showAdminToast?.('Delivery reassigned. The new rider can see it now.', 'success');
      if (result.notice) window.showAdminToast?.(result.notice, 'success');
    } catch (error) {
      const message = document.createElement('p');
      message.className = 'kitchen-inline-error';
      message.setAttribute('role', 'alert');
      message.textContent = error.message;
      button.insertAdjacentElement('beforebegin', message);
      button.disabled = false;
      button.textContent = 'Try again';
    }
  });

  // ---- Printing (assets/js/print-order.js) ----
  document.addEventListener('click', async (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const button = target?.closest('[data-print-order]');
    if (!(button instanceof HTMLButtonElement) || button.disabled) return;
    if (!window.RiceMotoPrint) {
      window.showAdminToast?.('Printing is unavailable. Refresh the page and try again.', 'error');
      return;
    }
    const label = button.textContent;
    button.disabled = true;
    button.textContent = 'Opening…';
    try {
      await window.RiceMotoPrint.printOrder(button.dataset.printOrder, button.dataset.printCopy);
    } catch (error) {
      window.showAdminToast?.(error.message, 'error');
    } finally {
      button.disabled = false;
      button.textContent = label;
    }
  });

  largeButton?.addEventListener('click', () => {
    const enabled = kitchenWorkspace?.classList.toggle('is-kitchen-large') || false;
    largeButton.setAttribute('aria-pressed', String(enabled));
    largeButton.textContent = enabled ? 'Standard text' : 'Large text';
  });

  refresh();
  // Every 20 s on screen; once a minute in a background tab (so alerts still sound, while
  // keeping requests low on limited hosting).
  window.setInterval(() => {
    if (!document.hidden || Date.now() - lastLoadedAt >= HIDDEN_REFRESH_MS) refresh();
  }, REFRESH_MS);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refresh(); });
  window.setInterval(() => {
    updateTimers();
    remindIfWaiting();
  }, 1000);
}
