// Rider app (rider/deliveries.php): active deliveries refreshed every 20 seconds, with a sound and
// vibration when a new one is assigned, completion with proof photo, and delivery history.
import { getJson } from '../shared/api.js';
import { parseServerDate } from '../shared/format.js';
import { createAlertSound } from '../shared/alert-sound.js';
import { copyText } from '../shared/clipboard.js';
import { historyTime, orderIdOf } from './format.js';
import { deliveryCardMarkup, emptyMarkup, errorMarkup, routeMapsFor } from './cards.js';
import { setupDeliveryHistory } from './history.js';
import { setupCompletionDialog } from './completion-dialog.js';

const root = document.querySelector('[data-rider-orders]');
const live = document.querySelector('[data-rider-live]');
const liveLabel = document.querySelector('[data-rider-live-label]');
const dialog = document.querySelector('[data-delivery-confirm-dialog]');
const completionForm = document.querySelector('[data-delivery-complete-form]');
const proofInput = document.querySelector('#delivery-proof-photo');

if (root && live && liveLabel && dialog instanceof HTMLDialogElement
  && completionForm instanceof HTMLFormElement && proofInput instanceof HTMLInputElement) {
  init();
}

function init() {
  const toast = (message, type) => window.showRiderToast?.(message, type);
  const muteButton = document.querySelector('[data-rider-mute]');
  const muteLabel = document.querySelector('[data-rider-mute-label]');

  let loading = false;
  let hasLoaded = false;
  let storePoint = null;
  let currentOrders = [];
  let knownOrderIds = new Set();
  const newOrderIds = new Set();

  // ---- New-delivery alert: sound (unless muted) and vibration ----
  const renderSound = (state) => {
    if (!muteButton || !muteLabel) return;
    const muted = state === 'muted';
    muteButton.setAttribute('aria-pressed', String(muted));
    muteButton.classList.toggle('is-sound-blocked', state === 'blocked');
    muteButton.setAttribute('aria-label', muted ? 'Unmute new delivery alerts'
      : state === 'blocked' ? 'Turn on sound for new delivery alerts' : 'Mute new delivery alerts');
    muteLabel.textContent = muted ? 'Sound off' : state === 'blocked' ? 'Tap for sound' : state === 'unsupported' ? 'No sound' : 'Sound on';
  };
  const sound = createAlertSound({ storageKey: 'riceMotoRiderMuted', onChange: renderSound });
  renderSound(sound.state());
  muteButton?.addEventListener('click', () => {
    if (sound.state() === 'blocked' || sound.justUnlocked()) {
      sound.unlock();
      return;
    }
    if (!sound.setMuted(!sound.isMuted())) toast('Mute preference could not be saved on this device.', 'error');
  });
  const playNewOrderAlert = () => {
    if (sound.isMuted()) return;
    try {
      navigator.vibrate?.([120, 80, 120]);
    } catch {
      // Vibration is optional.
    }
    sound.play('chime');
  };

  // ---- Active deliveries ----
  const showMaps = (orders) => window.RiceMotoRouteMap?.mount(root, routeMapsFor(orders, storePoint));

  const renderOrders = (orders) => {
    currentOrders = [...orders];
    const openedDetails = new Set(
      [...root.querySelectorAll('[data-order-items][open]')]
        .map((details) => details.closest('[data-delivery-card]')?.dataset.deliveryCard)
        .filter(Boolean),
    );
    // Oldest assignment first.
    const assignedAt = (order) => parseServerDate(historyTime(order, 'out_for_delivery') || order.created_at)?.getTime() ?? 0;
    const ordered = [...orders].sort((a, b) => assignedAt(a) - assignedAt(b));
    if (!ordered.length) {
      showMaps([]);
      root.innerHTML = emptyMarkup();
      return;
    }
    root.innerHTML = ordered.map((order) => deliveryCardMarkup(order, newOrderIds.has(orderIdOf(order)), storePoint)).join('');
    root.querySelectorAll('[data-order-items]').forEach((details) => {
      const orderId = details.closest('[data-delivery-card]')?.dataset.deliveryCard;
      details.open = Boolean(orderId && openedDetails.has(orderId));
    });
    newOrderIds.clear();
    showMaps(ordered);
  };

  const setRefreshing = (refreshing) => {
    live.classList.toggle('is-refreshing', refreshing);
    liveLabel.textContent = refreshing ? 'Live · Refreshing' : `Live · Updated ${new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit' }).format(new Date())}`;
    root.setAttribute('aria-busy', String(refreshing));
    document.querySelectorAll('[data-rider-refresh]').forEach((button) => { button.disabled = refreshing; });
  };

  const completion = setupCompletionDialog({
    dialog,
    form: completionForm,
    proofInput,
    csrf: window.RiceMotoRider?.csrf || '',
    toast,
    onCompleted: () => loadDeliveries(),
  });

  async function loadDeliveries({ automatic = false } = {}) {
    if (loading || document.hidden) return;
    // Don't redraw under the rider's finger or while the dialog is open.
    if (automatic && (completion.isOpen() || root.contains(document.activeElement))) return;
    loading = true;
    setRefreshing(true);
    try {
      const payload = await getJson('/api/orders/list.php', { fallbackError: 'The delivery list is temporarily unavailable.' });
      if (!Array.isArray(payload.orders)) throw new Error('The delivery list is in an unexpected format.');
      if (payload.store && Number.isFinite(Number(payload.store.lat)) && Number.isFinite(Number(payload.store.lng))) {
        storePoint = [Number(payload.store.lat), Number(payload.store.lng)];
      }
      const orders = payload.orders.filter((order) => order.status === 'out_for_delivery');
      const newOrders = hasLoaded ? orders.filter((order) => !knownOrderIds.has(orderIdOf(order))) : [];
      newOrders.forEach((order) => newOrderIds.add(orderIdOf(order)));
      if (newOrders.length) {
        playNewOrderAlert();
        toast(newOrders.length === 1
          ? `New delivery assigned: order ${newOrders[0].order_number || ''}.`
          : `${newOrders.length} new deliveries assigned.`, 'success');
      }
      knownOrderIds = new Set(orders.map(orderIdOf));
      hasLoaded = true;
      renderOrders(orders);
      setRefreshing(false);
    } catch (error) {
      setRefreshing(false);
      if (!hasLoaded) {
        showMaps([]);
        root.innerHTML = errorMarkup(error.message);
      } else {
        toast(`${error.message} Your current list is unchanged; retry when you can.`, 'error');
      }
      liveLabel.textContent = 'Live · Connection issue';
    } finally {
      loading = false;
    }
  }

  document.addEventListener('click', async (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;
    if (target.closest('[data-rider-refresh]')) {
      loadDeliveries();
      return;
    }
    const completeButton = target.closest('[data-complete-delivery]');
    if (completeButton) {
      const order = currentOrders.find((candidate) => orderIdOf(candidate) === completeButton.dataset.completeDelivery);
      if (order) completion.open(order);
      return;
    }
    const copyButton = target.closest('[data-copy-address]');
    if (copyButton) {
      const order = currentOrders.find((candidate) => orderIdOf(candidate) === copyButton.dataset.copyAddress);
      if (!order?.delivery_address) return;
      try {
        await copyText(order.delivery_address);
        toast('Delivery address copied.', 'success');
      } catch (error) {
        toast(error.message, 'error');
      }
    }
  });

  setupDeliveryHistory({ toast });
  loadDeliveries();
  window.setInterval(() => loadDeliveries({ automatic: true }), 20000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) loadDeliveries({ automatic: true });
  });
}
