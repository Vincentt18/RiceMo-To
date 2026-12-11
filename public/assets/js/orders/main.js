// Track Order (customer/orders.php): the customer's orders, refreshed every 8 seconds, with
// cancel, reorder, rating, online payment and order notifications.
import { escapeHtml as safe } from '../shared/html.js';
import { postJson, getJson } from '../shared/api.js';
import { allStatuses, destinationOf, etaText, isActive, isCancelled, isTracked } from './format.js';
import { emptyStateMarkup, orderCardMarkup } from './cards.js';
import { setupRatingDialog } from './rating-dialog.js';
import { setupOrderNotifications } from './notifications.js';
import { setupPayments } from './payments.js';
import { previewOrders } from './preview.js';

// How often an open Track Order page checks for updates. Each check is a request, and free hosts
// such as InfinityFree cap requests per day, so this stays at 15 s rather than near-real-time.
const REFRESH_MS = 15000;

const root = document.querySelector('[data-orders-list]');
if (root) init(root);

function init(root) {
  const csrf = root.dataset.csrf || '';
  const filterBar = document.querySelector('[data-orders-filters]');
  const filterButtons = [...document.querySelectorAll('[data-order-filter]')];
  const updatedLabel = document.querySelector('[data-orders-updated]');
  const cancelDialog = document.querySelector('[data-order-cancel-dialog]');
  const cancelDialogOrderNumber = cancelDialog?.querySelector('[data-order-cancel-number]');
  const cancelDialogClose = cancelDialog?.querySelector('[data-order-cancel-close]');
  const cancelDialogConfirm = cancelDialog?.querySelector('[data-order-cancel-confirm]');
  const previewMode = root.dataset.previewEnabled === '1' && new URLSearchParams(location.search).get('preview') === 'cards';

  let highlightedNumber = new URLSearchParams(location.search).get('number');
  const expandedOrders = new Set();
  let selectedFilter = 'active';
  let hasInitializedFilter = false;
  let allOrders = [];
  let refreshTimer = null;
  let hasLoaded = false;
  let lastOrdersSnapshot = '';
  let refreshing = false;
  let cancellationInProgress = false;
  let pendingCancellation = null;
  let storePoint = null;

  const rememberExpandedOrders = () => {
    root.querySelectorAll('details[data-order-number]').forEach((details) => {
      if (details.open) expandedOrders.add(details.dataset.orderNumber);
      else expandedOrders.delete(details.dataset.orderNumber);
    });
  };

  const renderEmptyState = () => {
    let popularDishes = [];
    try {
      popularDishes = JSON.parse(root.dataset.popular || '[]');
    } catch (error) {
      console.error('Unable to read the current popular menu items.', error);
    }
    root.innerHTML = emptyStateMarkup(popularDishes);
  };

  const cardFor = (order, past = false) => orderCardMarkup(order, {
    past,
    previewMode,
    highlighted: order.order_number === highlightedNumber,
    expanded: expandedOrders.has(String(order.order_number)),
    storePoint,
  });

  const mountRouteMaps = () => {
    if (!window.RiceMotoRouteMap) return;
    const routes = new Map();
    allOrders.filter(isTracked).forEach((order) => {
      const destination = destinationOf(order);
      if (storePoint && destination && order.route) {
        routes.set(`order-${String(order.id)}`, { store: storePoint, destination, route: order.route });
      }
    });
    window.RiceMotoRouteMap.mount(root, routes);
  };
  // Keep "minutes left" current between refreshes (cards are only re-rendered when orders change).
  window.setInterval(() => {
    root.querySelectorAll('[data-eta-at]').forEach((element) => {
      const etaMs = Number(element.dataset.etaAt);
      if (Number.isFinite(etaMs)) element.textContent = etaText(etaMs);
    });
  }, 30000);

  const renderOrders = () => {
    rememberExpandedOrders();
    const scrollY = window.scrollY;
    const focused = document.activeElement instanceof HTMLElement && root.contains(document.activeElement)
      ? { order: document.activeElement.dataset.focusOrder, action: document.activeElement.dataset.focusAction }
      : null;
    let orders = allOrders.filter((order) => allStatuses.has(order.status));
    if (highlightedNumber) {
      orders = orders.filter((order) => order.order_number === highlightedNumber);
    }
    filterBar.hidden = Boolean(highlightedNumber) || allOrders.length === 0;
    const activeOrders = orders.filter(isActive);
    const pastOrders = orders.filter((order) => order.status === 'completed');
    const cancelledOrders = orders.filter(isCancelled);
    if (!hasInitializedFilter && !highlightedNumber && orders.length) {
      selectedFilter = activeOrders.length ? 'active' : pastOrders.length ? 'past' : 'cancelled';
      hasInitializedFilter = true;
    }
    const highlightedOrder = highlightedNumber ? orders[0] : null;
    const filteredOrders = selectedFilter === 'active'
      ? activeOrders
      : selectedFilter === 'past' ? pastOrders : cancelledOrders;

    if (allOrders.length === 0 && !highlightedNumber) {
      renderEmptyState();
    } else if (highlightedNumber && !orders.length) {
      root.innerHTML = `<section class="account-card orders-empty"><h2>Order not found</h2><p>We couldn’t find that order in your account.</p><a class="primary-button" href="/customer/orders.php">View your orders</a></section>`;
    } else if (highlightedOrder) {
      root.innerHTML = cardFor(highlightedOrder, !isActive(highlightedOrder));
    } else if (!filteredOrders.length) {
      root.innerHTML = `<p class="account-card orders-loading">You don’t have any ${selectedFilter} orders right now.</p>`;
    } else {
      root.innerHTML = selectedFilter === 'active'
        ? activeOrders.map((order) => cardFor(order)).join('')
        : filteredOrders.map((order) => cardFor(order, true)).join('');
    }

    mountRouteMaps();
    filterButtons.forEach((button) => {
      const selected = button.dataset.orderFilter === selectedFilter;
      button.setAttribute('aria-selected', String(selected));
      button.tabIndex = selected ? 0 : -1;
    });
    document.querySelector('#orders-panel')?.setAttribute('aria-labelledby', `orders-tab-${selectedFilter}`);
    requestAnimationFrame(() => {
      if (focused?.order && focused.action) {
        const nextFocus = [...root.querySelectorAll('[data-focus-order]')].find((element) =>
          element.dataset.focusOrder === focused.order && element.dataset.focusAction === focused.action
        );
        nextFocus?.focus({ preventScroll: true });
      }
      const html = document.documentElement;
      const previousBehavior = html.style.scrollBehavior;
      html.style.scrollBehavior = 'auto';
      window.scrollTo(0, scrollY);
      html.style.scrollBehavior = previousBehavior;
    });
  };

  // ---- Cancel ----
  const cancelOrder = async ({ orderNumber, button, message }) => {
    cancellationInProgress = true;
    button.disabled = true;
    button.textContent = 'Cancelling…';
    message.hidden = true;
    try {
      const data = await postJson('/api/orders/cancel.php', { order_number: orderNumber }, csrf, {
        fallbackError: 'This order could not be cancelled.',
      });
      allOrders = allOrders.map((order) => order.order_number === orderNumber
        ? { ...order, status: 'cancelled', payment_status: data.payment_status || order.payment_status }
        : order);
      highlightedNumber = null;
      history.replaceState(null, '', location.pathname);
      lastOrdersSnapshot = '';
      selectedFilter = 'cancelled';
      hasInitializedFilter = true;
      renderOrders();
      if (updatedLabel) updatedLabel.textContent = data.message || 'Order cancelled. It is now listed under Cancelled.';
      requestAnimationFrame(() => document.querySelector('[data-order-filter="cancelled"]')?.focus());
    } catch (error) {
      message.textContent = error instanceof Error ? error.message : 'This order could not be cancelled. Please try again.';
      message.hidden = false;
    } finally {
      button.disabled = false;
      button.textContent = 'Cancel order';
      cancellationInProgress = false;
    }
  };

  const cancelDialogReady = cancelDialog instanceof HTMLDialogElement
    && cancelDialogOrderNumber instanceof HTMLElement
    && cancelDialogClose instanceof HTMLButtonElement
    && cancelDialogConfirm instanceof HTMLButtonElement;
  if (cancelDialogReady) {
    cancelDialogClose.addEventListener('click', () => cancelDialog.close());
    cancelDialog.addEventListener('click', (event) => {
      if (event.target === cancelDialog) cancelDialog.close();
    });
    cancelDialog.addEventListener('close', () => {
      pendingCancellation = null;
    });
    cancelDialogConfirm.addEventListener('click', async () => {
      const cancellation = pendingCancellation;
      pendingCancellation = null;
      cancelDialog.close();
      if (cancellation) await cancelOrder(cancellation);
    });
  }

  // ---- Filters (Active / Past / Cancelled tabs) ----
  const selectFilter = (filter) => {
    selectedFilter = filter;
    hasInitializedFilter = true;
    renderOrders();
  };
  filterButtons.forEach((button) => {
    button.addEventListener('click', () => selectFilter(button.dataset.orderFilter));
    button.addEventListener('keydown', (event) => {
      const index = filterButtons.indexOf(button);
      let nextIndex = index;
      if (event.key === 'ArrowRight' || event.key === 'ArrowDown') nextIndex = (index + 1) % filterButtons.length;
      else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') nextIndex = (index - 1 + filterButtons.length) % filterButtons.length;
      else if (event.key === 'Home') nextIndex = 0;
      else if (event.key === 'End') nextIndex = filterButtons.length - 1;
      else return;
      event.preventDefault();
      filterButtons[nextIndex].focus();
      selectFilter(filterButtons[nextIndex].dataset.orderFilter);
    });
  });

  root.addEventListener('toggle', (event) => {
    if (!(event.target instanceof HTMLDetailsElement) || !event.target.matches('[data-order-number]')) return;
    event.target.querySelector(':scope > summary')?.setAttribute('aria-expanded', String(event.target.open));
    if (event.target.open) expandedOrders.add(event.target.dataset.orderNumber);
    else expandedOrders.delete(event.target.dataset.orderNumber);
  }, true);

  // ---- Rating ----
  const ratingDialog = setupRatingDialog({
    dialog: document.querySelector('[data-order-rating-dialog]'),
    csrf,
    onSaved(orderNumber, rating) {
      const order = allOrders.find((entry) => entry.order_number === orderNumber);
      if (order) order.rating = rating;
      lastOrdersSnapshot = JSON.stringify(allOrders);
      renderOrders();
      const card = [...root.querySelectorAll('[data-order-card]')].find((element) => element.querySelector(`[data-order-rate="${CSS.escape(orderNumber)}"]`) || element.textContent.includes(orderNumber));
      const note = card?.querySelector('[data-order-message]');
      if (note) { note.textContent = 'Thank you for your feedback!'; note.hidden = false; }
    },
  });

  // ---- Reorder: put a past order's items back in the cart at today's prices ----
  const reorder = async (button, message) => {
    button.disabled = true;
    button.textContent = 'Checking…';
    message.hidden = true;
    try {
      const data = await postJson('/api/orders/reorder.php', { order_number: button.dataset.orderReorder }, csrf, {
        fallbackError: 'This order could not be reordered.',
      });
      if (!window.RiceMotoCart?.add) throw new Error('Your cart is unavailable right now. Please try again.');
      data.items.forEach((line) => {
        const options = Array.isArray(line.options) ? line.options : [];
        const addons = options.filter((option) => option.addon_id).map((option) => ({
          id: Number(option.addon_id),
          name: String(option.name || ''),
          price: Number(option.price || 0),
        }));
        const spice = options.find((option) => option.spice)?.spice || 'regular';
        const basePrice = Math.max(0, Number(line.unit_price) - addons.reduce((sum, addon) => sum + addon.price, 0));
        window.RiceMotoCart.add({
          id: Number(line.id),
          name: String(line.name),
          price: basePrice,
          image: String(line.image_url || ''),
        }, Number(line.quantity), addons, spice);
      });
      const skipped = Array.isArray(data.skipped) ? data.skipped : [];
      const dropped = Array.isArray(data.dropped_addons) ? data.dropped_addons : [];
      const notes = [];
      if (skipped.length) notes.push(`Not on the menu right now: ${skipped.join(', ')}.`);
      if (dropped.length) notes.push(`Extras no longer offered were left off: ${dropped.join(', ')}.`);
      message.textContent = `Added to your cart at today’s prices.${notes.length ? ` ${notes.join(' ')}` : ''}`;
      document.querySelector('[data-cart-open]')?.click();
    } catch (error) {
      const errorText = error instanceof Error ? error.message : '';
      message.textContent = errorText || 'This order could not be reordered. Please try again.';
    } finally {
      message.hidden = false;
      button.disabled = false;
      button.textContent = 'Order again';
    }
  };

  // ---- Card buttons ----
  root.addEventListener('click', async (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const rateButton = target?.closest('[data-order-rate]');
    if (rateButton) {
      ratingDialog.open(rateButton.dataset.orderRate, Number(rateButton.dataset.rating) || 0, rateButton.dataset.comment || '');
      return;
    }
    const quickAdd = target?.closest('[data-order-quick-add]');
    if (quickAdd) {
      if (!window.RiceMotoCart?.add) {
        console.error('The cart is unavailable; the popular dish was not added.');
        return;
      }
      window.RiceMotoCart.add(JSON.parse(quickAdd.dataset.orderQuickAdd), 1, [], 'regular');
      return;
    }
    if (target?.closest('[data-order-print]')) {
      window.print();
      return;
    }
    if (target?.closest('[data-order-help]')) {
      document.querySelector('[data-chat-toggle]')?.click();
      return;
    }

    const cancelButton = target?.closest('[data-order-cancel]');
    if (cancelButton) {
      const orderNumber = cancelButton.dataset.orderCancel;
      const message = cancelButton.closest('[data-order-card]')?.querySelector('[data-order-message]');
      if (!(cancelButton instanceof HTMLButtonElement) || !(message instanceof HTMLElement) || !orderNumber) return;
      if (!cancelDialogReady) {
        console.error('The order cancellation dialog is unavailable.');
        return;
      }
      pendingCancellation = { orderNumber, button: cancelButton, message };
      cancelDialogOrderNumber.textContent = orderNumber;
      cancelDialog.showModal();
      return;
    }

    const reorderButton = target?.closest('[data-order-reorder]');
    const message = reorderButton?.closest('[data-order-card]')?.querySelector('[data-order-message]');
    if (reorderButton instanceof HTMLButtonElement && message instanceof HTMLElement) {
      await reorder(reorderButton, message);
    }
  });

  const notifications = setupOrderNotifications({
    button: document.querySelector('[data-orders-notify]'),
    statusLabel: updatedLabel,
    previewMode,
  });

  // ---- Refresh: every 8 s while in view; every 30 s in the background when notifications are on ----
  const showRefreshError = (text) => {
    if (!hasLoaded) {
      root.innerHTML = `<p class="account-feedback is-error" role="alert">${safe(text)}</p>`;
      return;
    }
    let errorMessage = root.querySelector('[data-orders-refresh-error]');
    if (!errorMessage) {
      errorMessage = document.createElement('p');
      errorMessage.className = 'account-feedback is-error';
      errorMessage.dataset.ordersRefreshError = 'true';
      errorMessage.setAttribute('role', 'alert');
      root.prepend(errorMessage);
    }
    errorMessage.textContent = text;
  };

  async function refresh() {
    if ((document.visibilityState === 'hidden' && !notifications.isOn()) || refreshing) return;
    if ((cancelDialog instanceof HTMLDialogElement && cancelDialog.open) || ratingDialog.isOpen() || cancellationInProgress) {
      refreshTimer = window.setTimeout(refresh, REFRESH_MS);
      return;
    }
    refreshing = true;
    try {
      const data = await getJson('/api/orders/list.php', { fallbackError: 'Could not load your orders.' });
      const nextOrders = Array.isArray(data.orders) ? data.orders : [];
      if (data.store && Number.isFinite(Number(data.store.lat)) && Number.isFinite(Number(data.store.lng))) {
        storePoint = [Number(data.store.lat), Number(data.store.lng)];
      }
      const nextSnapshot = JSON.stringify(nextOrders);
      if (hasLoaded && nextSnapshot === lastOrdersSnapshot) {
        if (updatedLabel) updatedLabel.textContent = 'Updated just now';
        return;
      }
      if (hasLoaded) notifications.notifyChanges(allOrders, nextOrders);
      allOrders = nextOrders;
      lastOrdersSnapshot = nextSnapshot;
      hasLoaded = true;
      renderOrders();
      if (updatedLabel) updatedLabel.textContent = 'Updated just now';
    } catch (error) {
      if (updatedLabel) updatedLabel.textContent = 'Could not update just now';
      showRefreshError(error instanceof Error ? error.message : 'Could not refresh your orders.');
    } finally {
      refreshing = false;
      window.clearTimeout(refreshTimer);
      if (document.visibilityState !== 'hidden') refreshTimer = window.setTimeout(refresh, REFRESH_MS);
      else if (notifications.isOn()) refreshTimer = window.setTimeout(refresh, 30000);
    }
  }

  setupPayments({
    root,
    csrf,
    orderNumber: highlightedNumber,
    previewMode,
    reload() {
      lastOrdersSnapshot = '';
      refresh();
    },
  });

  document.addEventListener('visibilitychange', () => {
    window.clearTimeout(refreshTimer);
    if (document.visibilityState === 'hidden') {
      if (notifications.isOn()) refreshTimer = window.setTimeout(refresh, 30000);
      return;
    }
    refresh();
  });

  if (previewMode) {
    allOrders = previewOrders();
    hasLoaded = true;
    lastOrdersSnapshot = JSON.stringify(allOrders);
    if (updatedLabel) updatedLabel.textContent = 'Development preview · sample orders';
    renderOrders();
  } else {
    refresh();
  }
}
