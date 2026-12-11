// "Mark delivered": the confirmation dialog with a proof photo (file or camera) and, for cash
// orders, confirming the cash was collected.
import { postForm } from '../shared/api.js';
import { cashDetails, orderIdOf } from './format.js';

const MAX_PHOTO_BYTES = 5 * 1024 * 1024;
const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

/**
 * @param {{ dialog: HTMLDialogElement, form: HTMLFormElement, proofInput: HTMLInputElement, csrf: string,
 *           toast: (message: string, type: string) => void, onCompleted: () => Promise<void> }} options
 * @returns {{ open: (order: object) => void, isOpen: () => boolean }}
 */
export function setupCompletionDialog({ dialog, form, proofInput, csrf, toast, onCompleted }) {
  const message = document.querySelector('[data-delivery-confirm-message]');
  const confirmButton = document.querySelector('[data-delivery-confirm]');
  const cameraInput = document.querySelector('#delivery-proof-camera');
  const selection = document.querySelector('[data-proof-selection]');
  const codWrap = document.querySelector('[data-cod-confirm-wrap]');
  const codConfirm = document.querySelector('[data-cod-confirm]');
  const codAmount = document.querySelector('[data-cod-confirm-amount]');
  let selectedOrder = null;

  dialog.querySelector('[data-delivery-cancel]')?.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!selectedOrder || confirmButton.disabled) return;
    if (codConfirm.required && !codConfirm.checked) {
      codConfirm.focus();
      return;
    }
    const photo = proofInput.files?.[0] || cameraInput?.files?.[0];
    if (!photo || photo.size > MAX_PHOTO_BYTES || !PHOTO_TYPES.includes(photo.type)) {
      proofInput.setCustomValidity(photo ? 'Choose a JPG, PNG, or WebP photo smaller than 5 MB.' : 'Choose a proof photo to continue.');
      proofInput.reportValidity();
      proofInput.addEventListener('change', () => proofInput.setCustomValidity(''), { once: true });
      return;
    }

    const body = new FormData(form);
    body.set('proof', photo, photo.name || 'delivery-proof.jpg');
    body.append('order_id', orderIdOf(selectedOrder));
    confirmButton.disabled = true;
    confirmButton.textContent = 'Submitting…';
    try {
      await postForm('/api/deliveries/complete.php', body, csrf, { fallbackError: 'Delivery completion failed.' });
      dialog.close();
      form.reset();
      selectedOrder = null;
      toast('Delivery marked complete. Proof of delivery was submitted.', 'success');
      await onCompleted();
    } catch (error) {
      toast(`${error.message} Refresh deliveries to check the latest status, then retry if it remains active.`, 'error');
    } finally {
      confirmButton.disabled = false;
      confirmButton.textContent = 'Confirm delivery';
    }
  });

  // A photo from either input (gallery or camera) clears the other.
  [proofInput, cameraInput].forEach((input) => {
    input?.addEventListener('change', () => {
      const photo = input.files?.[0];
      if (!photo) return;
      const otherInput = input === proofInput ? cameraInput : proofInput;
      if (otherInput) otherInput.value = '';
      proofInput.setCustomValidity('');
      proofInput.required = input !== cameraInput;
      if (selection) selection.textContent = `${photo.name} · ${(photo.size / 1024 / 1024).toFixed(1)} MB`;
    });
  });

  return {
    open(order) {
      selectedOrder = order;
      form.reset();
      proofInput.required = true;
      const payment = cashDetails(order);
      message.textContent = payment.isCod
        ? `Confirm that order ${order.order_number} has been delivered. Cash to collect: ${payment.amount}. Add a proof photo and confirm the cash collection below.`
        : `Confirm that order ${order.order_number} has been delivered. Add a proof photo to complete this delivery.`;
      codWrap.classList.toggle('rider-hidden', !payment.isCod);
      codConfirm.required = payment.isCod;
      codAmount.textContent = payment.amount;
      if (selection) selection.textContent = 'No photo selected.';
      dialog.showModal();
      if (payment.isCod) codConfirm.focus();
      else proofInput.focus();
    },
    isOpen: () => dialog.open,
  };
}
