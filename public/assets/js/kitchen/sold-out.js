// Kitchen board → "Sold out" drawer: mark a dish the kitchen ran out of, or put it back on sale
// (POST /api/kitchen/sold-out.php). A sold-out dish can't be ordered anywhere until the store
// next opens; then it is back by itself. The toolbar button shows how many are sold out now.
import { escapeHtml as esc } from '../shared/html.js';
import { postJson, getJson } from '../shared/api.js';

const API = '/api/kitchen/sold-out.php';

/** Sets up the drawer. Returns { refresh } so the board can update the count while it polls. */
export function createSoldOutPanel({ csrf }) {
  const drawer = document.querySelector('[data-sold-out-drawer]');
  const openButton = document.querySelector('[data-sold-out-open]');
  const countBadge = document.querySelector('[data-sold-out-count]');
  const list = document.querySelector('[data-sold-out-list]');
  const search = document.querySelector('[data-sold-out-search]');
  if (!(drawer instanceof HTMLDialogElement) || !openButton || !list) return { refresh: () => {} };

  let items = [];
  let loaded = false;

  const renderCount = () => {
    const count = items.filter((item) => item.sold_out).length;
    if (countBadge) {
      countBadge.textContent = String(count);
      countBadge.hidden = count === 0;
    }
    openButton.setAttribute('aria-label', count ? `Sold out: ${count} ${count === 1 ? 'dish' : 'dishes'}` : 'Sold out: none');
    openButton.classList.toggle('has-sold-out', count > 0);
  };

  const row = (item) => `<li class="kitchen-sold-out-item${item.sold_out ? ' is-sold-out' : ''}">
      <span><b>${esc(item.name)}</b><small>${esc(item.sold_out ? item.back_label : item.category)}</small></span>
      <button type="button" class="kitchen-sold-out-toggle" data-sold-out-item="${Number(item.id)}" data-sold-out-next="${item.sold_out ? '0' : '1'}"
        aria-label="${esc(item.sold_out ? `Put ${item.name} back on sale` : `Mark ${item.name} sold out`)}">${item.sold_out ? 'Back on sale' : 'Mark sold out'}</button>
    </li>`;

  const render = () => {
    if (!loaded) return;
    const query = (search instanceof HTMLInputElement ? search.value : '').trim().toLowerCase();
    const shown = items.filter((item) => !query || item.name.toLowerCase().includes(query));
    const soldOut = shown.filter((item) => item.sold_out);
    const onSale = shown.filter((item) => !item.sold_out);
    if (!shown.length) {
      list.innerHTML = `<p class="kitchen-sold-out-empty">${items.length ? 'No dish matches that search.' : 'There are no dishes on the menu.'}</p>`;
      return;
    }
    list.innerHTML = [
      soldOut.length ? `<h3>Sold out now (${soldOut.length})</h3><ul>${soldOut.map(row).join('')}</ul>` : '',
      onSale.length ? `<h3>On the menu (${onSale.length})</h3><ul>${onSale.map(row).join('')}</ul>` : '',
    ].join('');
  };

  async function refresh() {
    try {
      const data = await getJson(API, { fallbackError: 'Could not load the dishes' });
      if (!Array.isArray(data.items)) throw new Error('The dishes response was invalid.');
      items = data.items;
      loaded = true;
      renderCount();
      // Don't redraw under someone's finger: the open list is redrawn after each change instead.
      if (!drawer.open || !list.querySelector('[data-sold-out-item]')) render();
    } catch (error) {
      if (drawer.open && !loaded) list.innerHTML = `<p role="alert" class="kitchen-error-state">${esc(error.message)}</p>`;
    }
  }

  openButton.addEventListener('click', () => {
    if (loaded) render();
    drawer.showModal();
    refresh().then(render);
  });
  drawer.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (event.target === drawer || target?.closest('[data-sold-out-close]')) drawer.close();
  });
  search?.addEventListener('input', render);

  list.addEventListener('click', async (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const button = target?.closest('[data-sold-out-item]');
    if (!(button instanceof HTMLButtonElement) || button.disabled) return;
    const itemId = Number(button.dataset.soldOutItem);
    const soldOut = button.dataset.soldOutNext === '1';
    button.disabled = true;
    button.textContent = 'Saving…';
    try {
      const result = await postJson(API, { item_id: itemId, sold_out: soldOut }, csrf, { fallbackError: 'Could not update the dish' });
      items = items.map((item) => (item.id === result.item.id ? result.item : item));
      renderCount();
      render();
      window.showAdminToast?.(soldOut
        ? `${result.item.name} is sold out. ${result.item.back_label}.`
        : `${result.item.name} is back on sale.`, 'success');
      list.querySelector(`[data-sold-out-item="${itemId}"]`)?.focus();
    } catch (error) {
      window.showAdminToast?.(error.message, 'error');
      await refresh();
      render();
    }
  });

  refresh();
  return { refresh: () => { if (!drawer.open) refresh(); } };
}
