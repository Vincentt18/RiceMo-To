// HTML for the Track Order page: order cards, progress tracker, delivery tracking, ratings,
// and the empty state. Pure functions: they read what they are given and return markup.
import { escapeHtml as safe, escapeAttribute as safeAttribute } from '../shared/html.js';
import { peso as formatPrice } from '../shared/format.js';
import {
  awaitingPayment, dateTime, destinationOf, etaText, isActive, isTracked, latestStatusTime,
  orderStatusLabel, orderTypeLabel, paymentLabel, starText, statusClass, statusIcon,
} from './format.js';

/** No orders yet: a friendly message plus popular dishes with Quick add buttons. */
export const emptyStateMarkup = (popularDishes) => {
  const popularMarkup = popularDishes.length
    ? `<section class="orders-empty-popular" aria-labelledby="orders-popular-title">
        <h3 id="orders-popular-title">Popular dishes to try</h3>
        <div class="orders-popular-list">${popularDishes.map((dish) => {
          const item = {
            id: Number(dish.id),
            name: String(dish.name || ''),
            price: Number(dish.price || 0),
            image: String(dish.image_url || ''),
          };
          const serialized = safeAttribute(JSON.stringify(item));
          const image = item.image || '/assets/images/rice-moto-seal.png';
          return `<article class="orders-popular-item">
            <img src="${safeAttribute(image)}" alt="" loading="lazy">
            <strong>${safe(item.name)}<br><span>${formatPrice(item.price)}</span></strong>
            <button type="button" data-order-quick-add="${serialized}" aria-label="${safeAttribute(`Add ${item.name} to your cart`)}">Quick add</button>
          </article>`;
        }).join('')}</div>
      </section>`
    : '';
  return `<section class="account-card orders-empty" aria-labelledby="orders-empty-title">
    <div class="orders-empty-icon" aria-hidden="true">
      <svg viewBox="0 0 48 48" focusable="false"><path d="M12 25h24l-3 13H15l-3-13Z"></path><path d="M8 22h32M18 17c-2-2 2-4 0-7m7 7c-2-2 2-4 0-7m7 7c-2-2 2-4 0-7"></path></svg>
    </div>
    <h2 id="orders-empty-title">No orders yet</h2>
    <p>Your first meal is just a few taps away.</p>
    <a class="primary-button" href="/index.php#menu">Browse the menu</a>
    ${popularMarkup}
  </section>`;
};

const orderProgress = (order) => {
  const deliverySteps = [
    { label: 'Received', statuses: ['pending', 'confirmed'] },
    { label: 'Preparing', statuses: ['preparing'] },
    { label: 'Ready', statuses: ['ready'] },
    { label: 'Out for delivery', statuses: ['out_for_delivery'] },
    { label: 'Delivered', statuses: ['completed'] },
  ];
  const pickupSteps = [
    { label: 'Received', statuses: ['pending', 'confirmed'] },
    { label: 'Preparing', statuses: ['preparing'] },
    { label: order.order_type === 'takeout' ? 'Ready for pickup' : 'Ready', statuses: ['ready'] },
    { label: order.order_type === 'takeout' ? 'Picked up' : 'Served', statuses: ['completed'] },
  ];
  const steps = order.order_type === 'delivery' ? deliverySteps : pickupSteps;
  const currentIndex = Math.max(0, steps.findIndex((step) => step.statuses.includes(order.status)));
  const history = Object.fromEntries((Array.isArray(order.history) ? order.history : []).map((entry) => [entry.status, entry.created_at]));
  const stepMarkup = steps.map((step, index) => {
    const currentStatus = step.statuses.includes(order.status);
    const pastStatusIndex = step.statuses.findIndex((status) => history[status]);
    const statusTimestamp = pastStatusIndex >= 0 ? history[step.statuses[pastStatusIndex]] : '';
    const state = index < currentIndex ? 'is-complete' : index === currentIndex ? 'is-current' : '';
    const time = statusTimestamp
      ? new Date(statusTimestamp).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
      : '';
    const check = index < currentIndex
      ? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"></path></svg>'
      : '';
    return `<li class="order-progress-step ${state}"${currentStatus ? ' aria-current="step"' : ''}>
      <span class="order-progress-marker" aria-hidden="true">${check}</span>
      <span class="order-progress-label">${step.label}</span>
      <small class="order-progress-time">${safe(time)}</small>
    </li>`;
  }).join('');
  return `<div class="order-progress-viewport" id="order-${safeAttribute(order.id)}-tracker">
    <ol class="order-progress" style="--step-count:${steps.length}" aria-label="Order progress">${stepMarkup}</ol>
  </div>`;
};

const orderItemsMarkup = (order) => (Array.isArray(order.items) ? order.items : []).map((item) => {
  let options = [];
  try {
    options = JSON.parse(item.options_json || '[]');
  } catch (error) {
    console.error(`Unable to read saved options for order ${order.order_number}.`, error);
  }
  const details = Array.isArray(options)
    ? options.map((option) => option.name || (option.spice ? `${option.spice.replaceAll('-', ' ')} spice` : '')).filter(Boolean).join(', ')
    : '';
  const image = item.image_url || '/assets/images/rice-moto-seal.png';
  const unitPrice = Number(item.unit_price || 0);
  return `<li class="order-item">
    <img src="${safeAttribute(image)}" alt="" loading="lazy">
    <span class="order-item-description">
      <span class="order-item-name">${safe(item.item_name)}</span>
      ${details ? `<span class="order-item-extras">${safe(details)}</span>` : ''}
      <span class="order-item-extras">Unit price ${formatPrice(unitPrice)}</span>
    </span>
    <span class="order-item-quantity">× ${Number(item.quantity) || 0}</span>
  </li>`;
}).join('');

/** Rider, arrival estimate and route map for a delivery that is on its way. */
const trackingMarkup = (order, storePoint) => {
  if (!isTracked(order)) return '';
  const rider = String(order.rider_name || '').trim();
  const dispatchedAt = latestStatusTime(order, 'out_for_delivery');
  const minutes = Number(order.route?.minutes);
  const etaMs = dispatchedAt && Number.isFinite(minutes) && minutes > 0 ? dispatchedAt.getTime() + minutes * 60000 : null;
  const routeMap = window.RiceMotoRouteMap;
  const showMap = Boolean(routeMap?.available() && storePoint && destinationOf(order) && order.route);
  return `<section class="order-tracking" aria-label="Delivery tracking for order ${safeAttribute(order.order_number)}">
    <p class="order-tracking-title"><span aria-hidden="true">🛵</span> Out for delivery${rider ? ` with ${safe(rider)}` : ''}</p>
    ${etaMs ? `<p class="order-tracking-eta" data-eta-at="${etaMs}">${safe(etaText(etaMs))}</p>` : '<p class="order-tracking-eta">Your rider is on the way.</p>'}
    ${showMap ? routeMap.placeholder(`order-${String(order.id)}`) : ''}
    ${showMap ? `<p class="order-tracking-note">${order.route.estimated ? 'The dashed line is a straight-line guide, not the exact road.' : 'The route your rider is likely to take from our kitchen.'} Times are estimates.</p>` : ''}
  </section>`;
};

/** Completed orders can be rated (or the rating changed) for 14 days. */
const ratingMarkup = (order, previewMode) => {
  if (previewMode || order.status !== 'completed') return '';
  const number = safeAttribute(order.order_number);
  if (order.rating) {
    const stars = Math.max(1, Math.min(5, Number(order.rating.rating) || 0));
    const comment = order.rating.comment ? String(order.rating.comment) : '';
    return `<div class="order-rating is-rated">
      <span class="order-rating-label">Your rating</span>
      <span class="order-rating-stars" role="img" aria-label="${stars} out of 5 stars">${starText(stars)}</span>
      ${comment ? `<q class="order-rating-comment">${safe(comment)}</q>` : ''}
      ${order.can_rate ? `<button type="button" class="order-rating-change" data-order-rate="${number}" data-rating="${stars}" data-comment="${safeAttribute(comment)}">Change</button>` : ''}
    </div>`;
  }
  if (!order.can_rate) return '';
  return `<div class="order-rating">
    <span class="order-rating-label">How was your order?</span>
    <button type="button" class="order-rate-button" data-order-rate="${number}">Rate this order</button>
  </div>`;
};

/**
 * One order. Active orders are shown open; past ones (past = true) as a collapsible summary.
 * @param {object} order
 * @param {{ past?: boolean, previewMode: boolean, highlighted: boolean, expanded: boolean, storePoint: number[]|null }} view
 */
export const orderCardMarkup = (order, { past = false, previewMode, highlighted, expanded, storePoint }) => {
  const statusText = orderStatusLabel(order);
  const statusBadge = `<span class="order-status-badge ${statusClass(order)}"><span aria-hidden="true">${statusIcon(order.status)}</span>${safe(statusText)}</span>`;
  const number = safeAttribute(order.order_number);
  const card = `<article class="account-card order-card" data-order-card>
    <header class="order-card-header">
      <div>
        <p class="order-number">Order ${safe(order.order_number)}</p>
        <time datetime="${safeAttribute(order.created_at)}">${safe(dateTime(order.created_at))}</time>
      </div>
      <div class="order-card-total">${formatPrice(order.total)}</div>
    </header>
    <div class="order-card-status">${statusBadge}</div>
    ${isActive(order) ? orderProgress(order) : ''}
    ${trackingMarkup(order, storePoint)}
    <dl class="order-meta">
      <div><dt>Order type</dt><dd>${safe(orderTypeLabel(order.order_type))}</dd></div>
      <div><dt>Payment</dt><dd>${safe(paymentLabel(order))}</dd></div>
    </dl>
    ${!previewMode && awaitingPayment(order) ? '<p class="order-pay-note">Finish paying so the kitchen can start. Unpaid orders are cancelled after 30 minutes.</p>' : ''}
    <ul class="order-items" aria-label="Items in order">${orderItemsMarkup(order)}</ul>
    ${ratingMarkup(order, previewMode)}
    <div class="order-card-actions">
      ${!previewMode && awaitingPayment(order) ? `<button class="order-pay-button" type="button" data-order-pay="${number}" data-focus-order="${number}" data-focus-action="pay">Pay now</button>` : ''}
      ${isActive(order) ? `<a class="order-track-link" href="#order-${safeAttribute(order.id)}-tracker" data-focus-order="${number}" data-focus-action="track">Track order</a>` : ''}
      ${!previewMode && order.status === 'pending' ? `<button class="order-cancel-button" type="button" data-order-cancel="${number}" data-focus-order="${number}" data-focus-action="cancel">Cancel order</button>` : ''}
      ${previewMode
        ? '<button type="button" disabled title="Reordering is disabled in the development preview">Preview only</button>'
        : `<button type="button" data-order-reorder="${number}" data-focus-order="${number}" data-focus-action="reorder">Order again</button>`}
      <button type="button" data-order-print data-focus-order="${number}" data-focus-action="print">Print receipt</button>
      <button type="button" data-order-help data-focus-order="${number}" data-focus-action="help">Need help?</button>
    </div>
    <p class="order-action-message" data-order-message role="status" aria-live="polite" hidden></p>
  </article>`;
  if (!past) return `<div id="order-${safeAttribute(order.id)}" class="order-card-wrap${highlighted ? ' order-highlight' : ''}">${card}</div>`;
  return `<details class="account-card past-order${highlighted ? ' order-highlight' : ''}" id="order-${safeAttribute(order.id)}" data-order-number="${number}"${expanded ? ' open' : ''}>
    <summary aria-expanded="${String(expanded)}" data-focus-order="${number}" data-focus-action="expand">
      <span class="past-order-summary">
        <strong>${safe(order.order_number)} · ${safe(dateTime(order.created_at))}</strong>
        <span>${statusBadge} · ${formatPrice(order.total)}</span>
      </span>
    </summary>
    <div class="past-order-content">${card}</div>
  </details>`;
};
