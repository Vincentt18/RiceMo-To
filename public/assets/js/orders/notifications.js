// Phone / desktop notifications when an order moves, while the site or installed app is open.

const STORAGE_KEY = 'riceMotoOrderNotifications';

const supported = () => 'Notification' in window && 'serviceWorker' in navigator && window.isSecureContext;

const statusNews = (order) => ({
  confirmed: 'Confirmed! The kitchen will start cooking shortly.',
  preparing: 'Your food is being prepared.',
  ready: order.order_type === 'delivery' ? 'Ready and waiting for a rider.' : 'Ready for pickup!',
  out_for_delivery: `On the way${order.rider_name ? ` with ${order.rider_name}` : ''}. 🛵`,
  completed: order.order_type === 'delivery' ? 'Delivered. Enjoy your meal!' : 'Completed. Thank you!',
  cancelled: 'Your order was cancelled.',
}[order.status] || '');

/**
 * @param {{ button: HTMLElement|null, statusLabel: HTMLElement|null, previewMode: boolean }} options
 *   button: the "Notify me" toggle. statusLabel: where to confirm that notifications are on.
 */
export function setupOrderNotifications({ button, statusLabel, previewMode }) {
  const isOn = () => {
    try {
      return supported() && Notification.permission === 'granted' && localStorage.getItem(STORAGE_KEY) !== 'off';
    } catch {
      return false;
    }
  };

  const renderButton = () => {
    if (!button) return;
    if (!supported() || previewMode || Notification.permission === 'denied') { button.hidden = true; return; }
    button.hidden = false;
    button.textContent = isOn() ? '🔕 Turn off order notifications' : '🔔 Notify me when my order moves';
    button.setAttribute('aria-pressed', String(isOn()));
  };

  button?.addEventListener('click', async () => {
    try {
      if (isOn()) {
        localStorage.setItem(STORAGE_KEY, 'off');
      } else {
        const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
        if (permission === 'granted') {
          localStorage.setItem(STORAGE_KEY, 'on');
          if (statusLabel) statusLabel.textContent = 'Notifications on. We’ll let you know when your order moves, while this page or the app is open.';
        }
      }
    } catch { /* storage blocked: leave as is */ }
    renderButton();
  });
  renderButton();

  /** Shows a notification for each order whose status changed or that was just paid. */
  const notifyChanges = (before, after) => {
    if (!isOn()) return;
    const previous = new Map(before.map((order) => [order.order_number, order]));
    after.forEach((order) => {
      const old = previous.get(order.order_number);
      const paidNow = old && old.payment_status !== 'paid' && order.payment_status === 'paid';
      if (!old || (old.status === order.status && !paidNow)) return;
      const body = old.status !== order.status ? statusNews(order) : 'Payment received. Thank you!';
      if (!body) return;
      navigator.serviceWorker.ready.then((registration) => registration.showNotification(`Order ${order.order_number}`, {
        body,
        icon: '/assets/icons/icon-192.png',
        badge: '/assets/icons/icon-192.png',
        tag: `order-${order.order_number}`,
        data: { url: `/customer/orders.php?number=${encodeURIComponent(order.order_number)}` },
      })).catch(() => {});
    });
  };

  return { isOn, notifyChanges };
}
