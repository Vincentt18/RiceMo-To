// Kitchen board → Auto-print: when it is on (per device, remembered here), every order confirmed
// from then on has its kitchen ticket printed once. The server hands each ticket to one device
// only (POST /api/kitchen/print-claim.php), so two kitchen tablets never print it twice; if
// printing fails the ticket is given back and tried again on the next refresh.
//
// For printing without a dialog, open the board in Chrome started with --kiosk-printing (README).
import { postJson } from '../shared/api.js';
import { parseServerDate } from '../shared/format.js';

const STORAGE_KEY = 'riceMotoKitchenAutoPrintSince';
const CLAIM_API = '/api/kitchen/print-claim.php';
// Times are compared on the server's clock (the order list sends it), not the device's. Orders
// confirmed up to this long before the switch was pressed still print (a refresh in flight).
const SLACK_MS = 5000;

export function createAutoPrint({ csrf, button }) {
  let since = Number(readSetting()) || 0; // 0: off
  const finished = new Set(); // orders this page already printed or that another device claimed
  let busy = false;
  let clockOffset = 0; // server time minus this device's time, from the latest order list

  function readSetting() {
    try { return window.localStorage.getItem(STORAGE_KEY); } catch { return null; }
  }
  function saveSetting(value) {
    try {
      if (value) window.localStorage.setItem(STORAGE_KEY, String(value));
      else window.localStorage.removeItem(STORAGE_KEY);
      return true;
    } catch {
      return false;
    }
  }

  const render = () => {
    if (!button) return;
    button.textContent = since ? 'Auto-print: on' : 'Auto-print: off';
    button.setAttribute('aria-pressed', String(Boolean(since)));
    button.title = since
      ? 'This device prints a kitchen ticket for every order as soon as it is confirmed.'
      : 'Turn on to print a kitchen ticket automatically when an order is confirmed (on this device).';
  };
  render();
  button?.addEventListener('click', () => {
    since = since ? 0 : Date.now() + clockOffset;
    if (!saveSetting(since)) window.showAdminToast?.('The auto-print setting could not be saved on this device.', 'error');
    render();
    window.showAdminToast?.(since
      ? 'Auto-print is on. New confirmed orders print here.'
      : 'Auto-print is off on this device.', 'success');
  });

  const shouldPrint = (order) => {
    if (!['confirmed', 'preparing'].includes(order.status) || order.kitchen_ticket_printed_at) return false;
    if (finished.has(String(order.id))) return false;
    const confirmedAt = parseServerDate(order.confirmed_at);
    return Boolean(confirmedAt) && confirmedAt.getTime() >= since - SLACK_MS;
  };

  async function printOne(order) {
    const claim = await postJson(CLAIM_API, { order_id: Number(order.id) }, csrf, { fallbackError: 'Could not claim the ticket' });
    finished.add(String(order.id));
    if (!claim.claimed) return; // another device has it
    try {
      if (!window.RiceMotoPrint) throw new Error('Printing is unavailable. Refresh the page.');
      await window.RiceMotoPrint.printOrder(claim.order_number, 'kitchen');
    } catch (error) {
      finished.delete(String(order.id));
      await postJson(CLAIM_API, { order_id: Number(order.id), release: true }, csrf).catch(() => {});
      throw error;
    }
  }

  /** Called with every refreshed order list. Prints one ticket at a time, oldest first. */
  async function handle(orders, serverTime) {
    const server = parseServerDate(serverTime);
    if (server) clockOffset = server.getTime() - Date.now();
    if (!since || busy) return;
    const queue = orders.filter(shouldPrint).sort((a, b) => String(a.confirmed_at).localeCompare(String(b.confirmed_at)));
    if (!queue.length) return;
    busy = true;
    try {
      for (const order of queue) await printOne(order);
    } catch (error) {
      window.showAdminToast?.(`Auto-print: ${error.message}`, 'error');
    } finally {
      busy = false;
    }
  }

  return { handle };
}
