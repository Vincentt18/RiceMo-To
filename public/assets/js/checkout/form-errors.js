// Checkout form validation messages: one under each field, plus one for the whole form.

/** 09XXXXXXXXX or +639XXXXXXXXX (spaces, dots, dashes and brackets allowed). */
export const phoneIsValid = (value) => {
  const normalized = value.replace(/[\s().-]+/g, '');
  return /^09\d{9}$/.test(normalized) || /^\+639\d{9}$/.test(normalized);
};

/**
 * @param {HTMLFormElement} form
 * @param {HTMLElement} formError the message shown for the whole form
 */
export function createFormErrors(form, formError) {
  const fieldMessage = (input) => document.querySelector(`[data-field-error="${input.id}"]`);
  const clearFormError = () => {
    formError.hidden = true;
    formError.textContent = '';
  };

  return {
    /** Marks a field invalid and shows its message. */
    set(input, message) {
      const error = fieldMessage(input);
      input.setAttribute('aria-invalid', 'true');
      if (error) {
        error.textContent = message;
        error.hidden = false;
      }
    },
    /** Clears one field's message (and the form message). */
    clear(input) {
      input.removeAttribute('aria-invalid');
      const error = fieldMessage(input);
      if (error) {
        error.textContent = '';
        error.hidden = true;
      }
      clearFormError();
    },
    clearAll() {
      document.querySelectorAll('[data-field-error]').forEach((error) => {
        error.textContent = '';
        error.hidden = true;
      });
      form.querySelectorAll('[aria-invalid="true"]').forEach((input) => input.removeAttribute('aria-invalid'));
      clearFormError();
    },
    /** Shows a message for the whole form and scrolls to it. */
    showForm(message, scroll = false) {
      formError.textContent = message;
      formError.hidden = false;
      if (scroll) formError.scrollIntoView({ behavior: 'smooth', block: 'center' });
    },
    /** Scrolls to a field and focuses it. */
    focus(input) {
      input.scrollIntoView({ behavior: 'smooth', block: 'center' });
      window.setTimeout(() => input.focus({ preventScroll: true }), 250);
    },
  };
}
