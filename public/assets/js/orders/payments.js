// Online payment (PayMongo) on Track Order: the "Pay now" button, and checking the payment when
// the customer comes back from PayMongo (works even if PayMongo's webhooks can't reach the site).
import { postJson } from '../shared/api.js';

/**
 * @param {{ root: HTMLElement, csrf: string, orderNumber: string|null, previewMode: boolean, reload: () => void }} options
 *   orderNumber: the order this page was opened for (?number=…). reload: refresh the order list now.
 */
export function setupPayments({ root, csrf, orderNumber, previewMode, reload }) {
  const notice = document.querySelector('[data-orders-payment-notice]');
  const showNotice = (text, success = false) => {
    if (!notice) return;
    notice.textContent = text;
    notice.classList.toggle('is-success', success);
    notice.hidden = false;
  };

  root.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-order-pay]') : null;
    if (!button) return;
    button.disabled = true;
    button.textContent = 'Opening payment…';
    try {
      const data = await postJson('/api/payments/pay.php', { order_number: button.dataset.orderPay }, csrf);
      if (typeof data.payment_url === 'string' && data.payment_url.startsWith('https://')) {
        window.location.href = data.payment_url;
        return;
      }
      showNotice('This order is already paid. Thank you!', true);
      reload();
    } catch (error) {
      showNotice(error instanceof Error ? error.message : 'Online payment is unavailable right now.');
      button.disabled = false;
      button.textContent = 'Pay now';
    }
  });

  const returnParams = new URLSearchParams(location.search);
  if (orderNumber && returnParams.get('paid') === '1' && !previewMode) {
    showNotice('Checking your payment…');
    const checkPayment = async (attempt) => {
      try {
        const data = await postJson('/api/payments/status.php', { order_number: orderNumber }, csrf);
        if (data.payment_status === 'paid') {
          showNotice('Payment received. Thank you! The kitchen will confirm your order shortly.', true);
          reload();
          return;
        }
        if (attempt < 4) { window.setTimeout(() => checkPayment(attempt + 1), 4000); return; }
        showNotice('We’re still waiting for PayMongo to confirm your payment. This page updates by itself; if you didn’t finish paying, tap Pay now.');
      } catch (error) {
        showNotice(error instanceof Error ? error.message : 'We could not check your payment just now.');
      }
    };
    checkPayment(1);
  } else if (orderNumber && returnParams.get('payment') === 'cancelled') {
    showNotice('Payment not finished. Tap Pay now on your order to try again. Unpaid orders are cancelled after 30 minutes.');
  }
}
