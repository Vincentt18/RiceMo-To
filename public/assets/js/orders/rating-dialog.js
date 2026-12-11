// The "Rate this order" dialog (1-5 stars and an optional comment).
import { postJson } from '../shared/api.js';

const RATING_WORDS = ['', 'Very poor', 'Poor', 'Okay', 'Good', 'Excellent'];

/**
 * @param {{ dialog: Element|null, csrf: string, onSaved: (orderNumber: string, rating: {rating: number, comment: string}) => void }} options
 * @returns {{ open: (orderNumber: string, stars: number, comment: string) => void, isOpen: () => boolean }}
 */
export function setupRatingDialog({ dialog, csrf, onSaved }) {
  const form = dialog?.querySelector('[data-order-rating-form]');
  if (!(dialog instanceof HTMLDialogElement) || !(form instanceof HTMLFormElement)) {
    return { open: () => {}, isOpen: () => false };
  }
  const numberLabel = dialog.querySelector('[data-order-rating-number]');
  const hint = dialog.querySelector('[data-order-rating-hint]');
  const commentInput = dialog.querySelector('[data-order-rating-comment]');
  const errorMessage = dialog.querySelector('[data-order-rating-error]');
  const submit = dialog.querySelector('[data-order-rating-submit]');
  let orderNumber = '';

  const chosenStars = () => Number(form.querySelector('input[name="rating"]:checked')?.value || 0);
  const syncStars = () => {
    const chosen = chosenStars();
    form.querySelectorAll('[data-star]').forEach((label) => {
      label.classList.toggle('is-on', Number(label.dataset.star) <= chosen);
    });
    if (hint) hint.textContent = chosen ? `${chosen} out of 5 · ${RATING_WORDS[chosen]}` : 'Tap a star to rate.';
  };
  const showError = (text) => {
    if (!errorMessage) return;
    errorMessage.textContent = text;
    errorMessage.hidden = false;
  };

  form.addEventListener('change', syncStars);
  dialog.querySelector('[data-order-rating-close]')?.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const stars = chosenStars();
    if (!stars) { showError('Choose from 1 to 5 stars.'); return; }
    if (submit) submit.disabled = true;
    try {
      const data = await postJson('/api/orders/rate.php', { order_number: orderNumber, rating: stars, comment: commentInput?.value || '' }, csrf, {
        fallbackError: 'Your rating could not be saved. Please try again.',
      });
      if (!data.ok) throw new Error(data.error || 'Your rating could not be saved. Please try again.');
      dialog.close();
      onSaved(orderNumber, { rating: data.rating, comment: data.comment });
    } catch (error) {
      showError(error instanceof Error ? error.message : 'Your rating could not be saved. Please try again.');
      if (submit) submit.disabled = false;
    }
  });

  return {
    open(number, stars, comment) {
      orderNumber = String(number || '');
      if (numberLabel) numberLabel.textContent = orderNumber;
      form.querySelectorAll('input[name="rating"]').forEach((input) => { input.checked = Number(input.value) === stars; });
      if (commentInput) commentInput.value = comment;
      if (errorMessage) errorMessage.hidden = true;
      if (submit) submit.disabled = false;
      syncStars();
      dialog.showModal();
      (form.querySelector('input[name="rating"]:checked') || form.querySelector('input[name="rating"]'))?.focus();
    },
    isOpen: () => dialog.open,
  };
}
