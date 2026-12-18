// Labels and small facts about an order, as shown on the customer's Track Order page.
import { parseServerDate } from '../shared/format.js';

export const activeStatuses = new Set(['pending', 'confirmed', 'preparing', 'ready', 'out_for_delivery']);
export const allStatuses = new Set([...activeStatuses, 'completed', 'cancelled']);

export const titleCase = (status) => status.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

/** "Dec 9, 4:33 PM"; the year is added only for other years ("Nov 19, 2025, 6:33 PM"). */
export const dateTime = (value) => {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return 'Date unavailable';
  const options = { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' };
  if (date.getFullYear() !== new Date().getFullYear()) options.year = 'numeric';
  return date.toLocaleString('en-US', options);
};

export const statusIcon = (status) => ({
  pending: '◷',
  confirmed: '✓',
  preparing: '♨',
  ready: '✓',
  out_for_delivery: '➜',
  completed: '✓',
  cancelled: '×',
}[status] || '•');

export const isActive = (order) => activeStatuses.has(order.status);
export const isCancelled = (order) => order.status === 'cancelled';
export const statusClass = (order) => isCancelled(order) ? 'is-cancelled' : order.status === 'completed' ? 'is-completed' : 'is-active';

export const orderTypeLabel = (orderType) => ({
  delivery: 'Delivery',
  takeout: 'Pickup',
  dine_in: 'Dine-in',
}[orderType] || titleCase(orderType || 'unknown'));

export const orderStatusLabel = (order) => order.status === 'completed'
  ? order.order_type === 'delivery' ? 'Delivered' : order.order_type === 'takeout' ? 'Picked up' : 'Served'
  : titleCase(order.status);

export const paymentLabel = (order) => {
  if (order.payment_method === 'online') {
    return { paid: 'Paid online', refunded: 'Paid online · refunded' }[order.payment_status] || 'Online · waiting for payment';
  }
  if (order.payment_method === 'cod' && order.paid_via === 'gcash') return 'GCash at the counter';
  return ({ cod: 'Cash', sandbox: 'Demo payment' }[order.payment_method] || titleCase(order.payment_method || 'unknown'));
};

export const awaitingPayment = (order) => order.payment_method === 'online' && order.payment_status === 'unpaid' && order.status === 'pending';

// ---- Delivery tracking ----
export const latestStatusTime = (order, status) => (Array.isArray(order.history) ? order.history : [])
  .filter((entry) => entry.status === status)
  .map((entry) => parseServerDate(entry.created_at))
  .filter(Boolean)
  .reduce((latest, date) => (!latest || date > latest ? date : latest), null);

/** [lat, lng] of the delivery pin, or null. */
export const destinationOf = (order) => {
  const lat = Number(order.delivery_lat);
  const lng = Number(order.delivery_lng);
  return order.delivery_lat !== null && order.delivery_lng !== null && Number.isFinite(lat) && Number.isFinite(lng) ? [lat, lng] : null;
};

export const etaText = (etaMs) => {
  const minutesLeft = Math.ceil((etaMs - Date.now()) / 60000);
  const clock = new Date(etaMs).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  if (minutesLeft <= 0) return `Should arrive any minute now (expected around ${clock}).`;
  return `Arriving around ${clock} · about ${minutesLeft} min left.`;
};

export const isTracked = (order) => order.order_type === 'delivery' && order.status === 'out_for_delivery';

export const starText = (stars) => '★'.repeat(stars) + '☆'.repeat(5 - stars);
