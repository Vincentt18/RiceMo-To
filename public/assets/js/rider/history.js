// The rider's delivery history: period filter (today / 7 days / 30 days / all), totals,
// deliveries grouped by day, and "Show older deliveries" paging.
import { escapeHtml } from '../shared/html.js';
import { pesoGrouped as money } from '../shared/format.js';
import { getJson } from '../shared/api.js';
import { dayHeading, duration, formatDateTime, timeOnly } from './format.js';

const PERIOD_NAMES = { today: 'today', week: 'in the last 7 days', month: 'in the last 30 days', all: 'yet' };

const historyCard = (order) => {
  let paymentLabel = 'Paid online';
  let paymentClass = 'is-online';
  if (order.payment_method === 'cod' && order.paid_via) {
    paymentLabel = 'Paid at the counter';
  } else if (order.payment_method === 'cod') {
    paymentLabel = order.cod_remitted_at ? `Cash remitted ${formatDateTime(order.cod_remitted_at)}` : 'Cash to remit';
    paymentClass = order.cod_remitted_at ? 'is-remitted' : 'is-pending';
  }
  const items = Number(order.item_count) || 0;
  const took = duration(order.delivery_minutes);
  const facts = [
    `Delivered ${escapeHtml(timeOnly(order.completed_at))}`,
    took ? `took ${escapeHtml(took)}` : '',
    items ? `${items} ${items === 1 ? 'item' : 'items'}` : '',
  ].filter(Boolean).join(' · ');
  return `<article class="rider-history-card">
    <div class="rider-history-card-top">
      <div>
        <h3>Order ${escapeHtml(order.order_number)}</h3>
        <p>${escapeHtml(order.customer_name || 'Customer')}</p>
      </div>
      <strong class="rider-history-total">${money(order.total)}</strong>
    </div>
    ${order.delivery_address ? `<p class="rider-history-address">${escapeHtml(order.delivery_address)}</p>` : ''}
    <p class="rider-history-facts">${facts}</p>
    <div class="rider-history-card-meta">
      <span class="rider-history-payment ${paymentClass}">${escapeHtml(paymentLabel)}</span>
      ${Number(order.has_photo) ? `<a class="rider-history-proof" href="/api/deliveries/proof.php?order_id=${Number(order.id)}" target="_blank" rel="noopener">View proof photo</a>` : '<span class="rider-history-proof is-deleted">Photo deleted after 90 days</span>'}
    </div>
  </article>`;
};

const summaryMarkup = (summary) => {
  const dueCount = Number(summary.cod_due_count) || 0;
  const average = summary.avg_minutes === null || summary.avg_minutes === undefined ? '—' : escapeHtml(duration(summary.avg_minutes));
  return `<article class="rider-history-stat"><span>Deliveries</span><strong>${Number(summary.completed_count || 0)}</strong></article>
    <article class="rider-history-stat"><span>Average time</span><strong>${average}</strong></article>
    <article class="rider-history-stat"><span>Cash collected</span><strong>${money(summary.cash_collected)}</strong></article>
    <article class="rider-history-stat ${dueCount ? 'is-due' : ''}"><span>Cash to remit</span><strong>${money(summary.cod_due)}</strong>${dueCount ? `<small>${dueCount} ${dueCount === 1 ? 'order' : 'orders'}, all time</small>` : '<small>All handed over</small>'}</article>`;
};

/** @param {{ toast: (message: string, type: string) => void }} options */
export function setupDeliveryHistory({ toast }) {
  const list = document.querySelector('[data-rider-history-list]');
  const summary = document.querySelector('[data-rider-history-summary]');
  const refreshButton = document.querySelector('[data-rider-history-refresh]');
  const moreButton = document.querySelector('[data-rider-history-more]');
  const periodButtons = [...document.querySelectorAll('[data-history-period]')];
  if (!list || !summary) return;

  let period = 'week';
  let items = [];
  let loading = false;

  const render = (payload) => {
    summary.innerHTML = summaryMarkup(payload.summary || {});
    list.setAttribute('aria-busy', 'false');
    if (moreButton) moreButton.hidden = !payload.has_more;
    if (!items.length) {
      list.innerHTML = `<p class="rider-history-empty">No completed deliveries ${PERIOD_NAMES[period] || 'yet'}. Completed orders will appear here.</p>`;
      return;
    }
    const groups = [];
    items.forEach((order) => {
      const heading = dayHeading(order.completed_at);
      const group = groups[groups.length - 1];
      if (group && group.heading === heading) group.orders.push(order);
      else groups.push({ heading, orders: [order] });
    });
    list.innerHTML = groups.map((group) => `<section class="rider-history-day" aria-label="${escapeHtml(group.heading)}">
      <h3 class="rider-history-day-heading"><span>${escapeHtml(group.heading)}</span><small>${group.orders.length} ${group.orders.length === 1 ? 'delivery' : 'deliveries'}${payload.has_more && group === groups[groups.length - 1] ? '+' : ''}</small></h3>
      ${group.orders.map(historyCard).join('')}
    </section>`).join('');
  };

  const load = async ({ append = false } = {}) => {
    if (loading) return;
    loading = true;
    if (!append) items = [];
    list.setAttribute('aria-busy', 'true');
    if (refreshButton) refreshButton.disabled = true;
    if (moreButton) { moreButton.disabled = true; if (append) moreButton.textContent = 'Loading…'; }
    try {
      const query = new URLSearchParams({ period, offset: String(items.length) });
      const payload = await getJson(`/api/deliveries/history.php?${query}`, { fallbackError: 'Delivery history is temporarily unavailable.' });
      if (!Array.isArray(payload.deliveries) || !payload.summary) {
        throw new Error('Delivery history is in an unexpected format.');
      }
      items = items.concat(payload.deliveries);
      render(payload);
    } catch (error) {
      list.setAttribute('aria-busy', 'false');
      if (append) {
        toast(error.message, 'error');
      } else {
        list.innerHTML = `<p class="rider-history-error" role="alert">${escapeHtml(error.message)} Try refreshing the history.</p>`;
        if (moreButton) moreButton.hidden = true;
      }
    } finally {
      loading = false;
      if (refreshButton) refreshButton.disabled = false;
      if (moreButton) { moreButton.disabled = false; moreButton.textContent = 'Show older deliveries'; }
    }
  };

  periodButtons.forEach((button) => {
    button.addEventListener('click', () => {
      if (loading || button.dataset.historyPeriod === period) return;
      period = button.dataset.historyPeriod;
      periodButtons.forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
      load();
    });
  });
  moreButton?.addEventListener('click', () => load({ append: true }));
  refreshButton?.addEventListener('click', () => load());
  window.addEventListener('hashchange', () => {
    if (window.location.hash === '#history') load();
  });
  if (window.location.hash === '#history') load();
}
