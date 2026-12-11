// Facts about a delivery as the rider sees them: times (Manila), cash to collect, item options,
// map links.
import { parseServerDate, pesoGrouped } from '../shared/format.js';

export const orderIdOf = (order) => String(order.id);

/** Latest matching history time: a reassigned delivery has more than one out_for_delivery step. */
export const historyTime = (order, status) => (order.history || []).filter((entry) => entry.status === status).pop()?.created_at || '';

const manilaFormat = (options) => new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', ...options });

/** "Dec 9, 4:33 PM" in Manila time. */
export const formatDateTime = (value) => {
  const date = parseServerDate(value);
  if (!date) return 'Time unavailable';
  return manilaFormat({ month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(date);
};

export const timeOnly = (value) => {
  const date = parseServerDate(value);
  return date ? manilaFormat({ hour: 'numeric', minute: '2-digit' }).format(date) : '—';
};

const manilaDayKey = (date) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).format(date);

/** "Today", "Yesterday" or "Mon, Dec 8". */
export const dayHeading = (value) => {
  const date = parseServerDate(value);
  if (!date) return 'Date unavailable';
  const key = manilaDayKey(date);
  if (key === manilaDayKey(new Date())) return 'Today';
  if (key === manilaDayKey(new Date(Date.now() - 86400000))) return 'Yesterday';
  return manilaFormat({ weekday: 'short', month: 'short', day: 'numeric' }).format(date);
};

/** "25 min" or "1 h 5 min"; '' when unknown. */
export const duration = (minutes) => {
  if (minutes === null || minutes === undefined) return '';
  const value = Number(minutes);
  if (value < 60) return `${value} min`;
  return `${Math.floor(value / 60)} h ${value % 60} min`;
};

/** Whether the rider collects cash for this order, and how to say so. */
export const cashDetails = (order) => {
  const isCod = order.payment_method === 'cod' && order.payment_status !== 'paid';
  return {
    isCod,
    label: isCod ? 'Cash to collect' : 'Paid online',
    note: isCod ? 'Please collect this amount from the customer.' : 'No cash collection is due for this order.',
    amount: pesoGrouped(order.total),
  };
};

/** "Fried egg, Extra rice" from an item's saved options (JSON text, array or object). */
export const formatOptions = (raw) => {
  if (!raw) return '';
  let value = raw;
  if (typeof raw === 'string') {
    try {
      value = JSON.parse(raw);
    } catch {
      return '';
    }
  }
  const names = (list, extraKey) => list.map((item) => {
    if (typeof item === 'string' || typeof item === 'number') return String(item);
    if (item && typeof item === 'object') return item.name || item.label || (extraKey ? item[extraKey] : '') || '';
    return '';
  }).filter(Boolean).join(', ');
  if (Array.isArray(value)) return names(value, 'addon_name');
  if (value && typeof value === 'object') return names(Object.values(value));
  return '';
};

/** Google Maps link to the delivery pin (or the address when there is no pin); '' when neither. */
export const mapUrl = (order) => {
  const lat = Number(order.delivery_lat);
  const lng = Number(order.delivery_lng);
  const hasPin = order.delivery_lat !== null && order.delivery_lat !== ''
    && order.delivery_lng !== null && order.delivery_lng !== ''
    && Number.isFinite(lat) && lat >= -90 && lat <= 90
    && Number.isFinite(lng) && lng >= -180 && lng <= 180;
  const destination = hasPin ? `${lat},${lng}` : String(order.delivery_address || '');
  return destination ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(destination)}` : '';
};

/** [lat, lng] of the delivery pin, or null. */
export const destinationOf = (order) => {
  const lat = Number(order.delivery_lat);
  const lng = Number(order.delivery_lng);
  return order.delivery_lat !== null && order.delivery_lng !== null && Number.isFinite(lat) && Number.isFinite(lng) ? [lat, lng] : null;
};
