// HTML for the rider's active deliveries: one card per order, plus empty and error states.
import { escapeHtml, escapeAttribute } from '../shared/html.js';
import { pesoGrouped as money } from '../shared/format.js';
import { cashDetails, destinationOf, formatDateTime, formatOptions, historyTime, mapUrl, orderIdOf } from './format.js';

const PHONE_ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3H4a1 1 0 0 0-1 1c0 9.4 7.6 17 17 17a1 1 0 0 0 1-1v-3l-5-2-2 2a14 14 0 0 1-8-8l2-2-1-5Z"/></svg>';
const PIN_ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>';
const COPY_ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"/></svg>';

const itemsMarkup = (order) => {
  const items = Array.isArray(order.items) ? order.items : [];
  const summary = items.length ? `${items.length} ${items.length === 1 ? 'item' : 'items'} · tap to view` : 'Details unavailable';
  const lines = items.length
    ? items.map((item) => {
        const options = formatOptions(item.options_json);
        return `<li><span><b>${escapeHtml(item.quantity)} × ${escapeHtml(item.item_name)}</b>${options ? `<small>${escapeHtml(options)}</small>` : ''}</span><strong>${money(item.line_total ?? Number(item.unit_price || 0) * Number(item.quantity || 0))}</strong></li>`;
      }).join('')
    : '<li><span>Item details are unavailable for this delivery.</span></li>';
  return `<details class="rider-item-details" data-order-items><summary>Order items <span>${summary}</span></summary><ul class="rider-items-list">${lines}</ul></details>`;
};

const phoneLink = (order) => {
  const dialable = String(order.customer_phone || '').replace(/[^\d+]/g, '');
  return dialable
    ? `<a class="rider-quick-action" href="tel:${escapeAttribute(dialable)}" aria-label="${escapeAttribute(`Call ${order.customer_name || 'customer'}`)}">${PHONE_ICON}<span>Call customer</span></a>`
    : `<button class="rider-quick-action" type="button" disabled aria-label="Customer phone number is unavailable">${PHONE_ICON}<span>Phone unavailable</span></button>`;
};

const stepperMarkup = () => `<ol class="rider-stepper" aria-label="Delivery progress. Assigned. Pickup status is not separately recorded. On the way, current step. Delivered, next step.">
  <li class="rider-step is-complete"><span class="rider-step-dot" aria-hidden="true">✓</span><span>Assigned</span></li>
  <li class="rider-step is-untracked"><span class="rider-step-dot" aria-hidden="true">–</span><span>Picked up</span></li>
  <li class="rider-step is-current"><span class="rider-step-dot" aria-hidden="true">3</span><span aria-current="step">On the way</span></li>
  <li class="rider-step"><span class="rider-step-dot" aria-hidden="true">4</span><span>Delivered</span></li>
</ol><p class="rider-step-note">Pickup is not recorded separately by the current order status history.</p>`;

/** Kitchen-to-customer route map: the same route the delivery fee was based on. */
const routeMarkup = (order, storePoint) => {
  const routeMap = window.RiceMotoRouteMap;
  if (!routeMap?.available() || !storePoint || !destinationOf(order) || !order.route) return '';
  const km = Number(order.delivery_distance_km);
  const minutes = Number(order.route.minutes);
  const facts = [
    Number.isFinite(km) && order.delivery_distance_km !== null ? `${km.toFixed(1)} km` : '',
    Number.isFinite(minutes) && minutes > 0 ? `about ${minutes} min` : '',
  ].filter(Boolean).join(' · ');
  const note = order.route.estimated
    ? 'Straight line only. The road route wasn’t available when this order was placed.'
    : 'Road route from the kitchen. Use Open in Maps for turn-by-turn directions.';
  return `<section class="rider-route" aria-label="${escapeAttribute(`Route for order ${order.order_number}`)}">
        <div class="rider-route-head"><p class="rider-section-label">Route</p>${facts ? `<strong>${escapeHtml(facts)}</strong>` : ''}</div>
        ${routeMap.placeholder(`rider-${orderIdOf(order)}`)}
        <p class="rider-route-note">${note}</p>
      </section>`;
};

/** The route maps to mount for these orders (id → { store, destination, route }). */
export const routeMapsFor = (orders, storePoint) => {
  const routes = new Map();
  orders.forEach((order) => {
    const destination = destinationOf(order);
    if (storePoint && destination && order.route) {
      routes.set(`rider-${orderIdOf(order)}`, { store: storePoint, destination, route: order.route });
    }
  });
  return routes;
};

export const deliveryCardMarkup = (order, isNew, storePoint) => {
  const orderId = orderIdOf(order);
  const number = order.order_number;
  const payment = cashDetails(order);
  const address = String(order.delivery_address || '');
  const map = mapUrl(order);
  const assignedAt = historyTime(order, 'out_for_delivery') || order.created_at;
  const addressAction = map
    ? `<a class="rider-quick-action" href="${escapeAttribute(map)}" target="_blank" rel="noopener noreferrer" aria-label="${escapeAttribute(`Open directions for order ${number} in Maps`)}">${PIN_ICON}<span>Open in Maps</span></a>`
    : `<button class="rider-quick-action" type="button" disabled aria-label="Delivery address is unavailable">${PIN_ICON}<span>Address unavailable</span></button>`;
  const copyAction = address
    ? `<button class="rider-quick-action" type="button" data-copy-address="${escapeAttribute(orderId)}" aria-label="${escapeAttribute(`Copy delivery address for order ${number}`)}">${COPY_ICON}<span>Copy address</span></button>`
    : `<button class="rider-quick-action" type="button" disabled aria-label="Delivery address is unavailable">${COPY_ICON}<span>Address unavailable</span></button>`;
  return `<article class="rider-delivery-card${isNew ? ' is-new' : ''}" data-delivery-card="${escapeAttribute(orderId)}">
    <header class="rider-card-head">
      <div>
        <p class="rider-order-number">Order ${escapeHtml(number)}</p>
        <h2 class="rider-customer-name">${escapeHtml(order.customer_name || 'Customer')}</h2>
        <p class="rider-order-time">Order placed ${escapeHtml(formatDateTime(order.created_at))} · Assigned ${escapeHtml(formatDateTime(assignedAt))}</p>
      </div>
      <span class="rider-status-badge">On the way</span>
    </header>
    <div class="rider-order-body">
      <div class="rider-address-block">
        <p class="rider-section-label">Delivery address</p>
        <p class="rider-address">${escapeHtml(address || 'Delivery address unavailable')}</p>
      </div>
      ${routeMarkup(order, storePoint)}
      ${itemsMarkup(order)}
      <section class="rider-cash-panel${payment.isCod ? ' is-cod' : ''}" aria-label="Payment details">
        <p class="rider-cash-label">${payment.label}</p>
        <strong class="rider-cash-amount">${payment.amount}</strong>
        <p class="rider-payment-note">${payment.note}</p>
      </section>
      <div>${stepperMarkup()}</div>
      <nav class="rider-quick-actions" aria-label="${escapeAttribute(`Quick actions for order ${number}`)}">
        ${phoneLink(order)}
        ${addressAction}
        ${copyAction}
      </nav>
      <div class="rider-card-action">
        <button class="rider-button-primary" type="button" data-complete-delivery="${escapeAttribute(orderId)}">Mark delivered</button>
      </div>
    </div>
  </article>`;
};

export const emptyMarkup = () => `<div class="rider-empty-state">
  <div class="rider-empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 7.5h11v10H3zM14 11h4l3 3v3h-7zM7 17.5a1.5 1.5 0 1 0 0 .01M18 17.5a1.5 1.5 0 1 0 0 .01"/></svg></div>
  <h2>You’re all caught up</h2>
  <p>New deliveries will appear here.</p>
  <button class="rider-button" type="button" data-rider-refresh>Refresh deliveries</button>
</div>`;

export const errorMarkup = (message) => `<div class="rider-error-state" role="alert">
  <h2>Couldn’t refresh deliveries</h2>
  <p>${escapeHtml(message)} Check your connection and try again.</p>
  <button class="rider-button" type="button" data-rider-refresh>Try again</button>
</div>`;
