(() => {
  document.querySelectorAll('[data-password-visibility]').forEach((button) => {
    const input = document.getElementById(button.getAttribute('aria-controls'));
    if (!(input instanceof HTMLInputElement)) return;
    button.addEventListener('click', () => {
      const visible = input.type === 'password';
      input.type = visible ? 'text' : 'password';
      button.textContent = visible ? 'Hide' : 'Show';
      button.setAttribute('aria-pressed', String(visible));
      const fieldLabel = input.labels?.[0]?.textContent.trim().toLowerCase() || 'password';
      button.setAttribute('aria-label', `${visible ? 'Hide' : 'Show'} ${fieldLabel}`);
    });
  });

  const password = document.querySelector('#new-password');
  if (!(password instanceof HTMLInputElement)) return;
  const currentPassword = document.querySelector('#current-password');
  const confirmPassword = document.querySelector('#confirm-password');
  const strength = document.querySelector('[data-password-strength]');
  const strengthBar = document.querySelector('[data-password-strength-bar]');
  const strengthValue = document.querySelector('[data-password-strength-value]');
  const matchMessage = document.querySelector('[data-password-match]');
  const lengthRule = document.querySelector('[data-password-rule="length"]');
  const differentRule = document.querySelector('[data-password-rule="different"]');

  const updateRule = (element, met) => {
    if (!element) return;
    element.classList.toggle('is-met', met);
    const icon = element.querySelector('span');
    if (icon) icon.textContent = met ? '✓' : '○';
  };
  const updatePasswordFeedback = () => {
    const value = password.value;
    const characterCount = Array.from(value).length;
    const hasLength = characterCount >= 10;
    const isDifferent = value !== '' && currentPassword instanceof HTMLInputElement && value !== currentPassword.value;
    updateRule(lengthRule, hasLength);
    updateRule(differentRule, isDifferent);

    const strengthLevel = value ? Math.min(4, Math.max(1, Math.ceil(characterCount / 5))) : 0;
    const strengthNames = ['Not entered', 'Weak', 'Fair', 'Good', 'Strong'];
    const strengthColors = ['#e4e4e7', '#b91c1c', '#d97706', '#65a30d', '#15803d'];
    if (strength instanceof HTMLElement) {
      strength.setAttribute('aria-valuenow', String(strengthLevel));
      strength.setAttribute('aria-valuetext', strengthNames[strengthLevel]);
    }
    if (strengthBar instanceof HTMLElement) {
      strengthBar.style.width = `${strengthLevel * 25}%`;
      strengthBar.style.backgroundColor = strengthColors[strengthLevel];
    }
    if (strengthValue) strengthValue.textContent = strengthNames[strengthLevel];

    if (confirmPassword instanceof HTMLInputElement && matchMessage instanceof HTMLElement) {
      const hasConfirmation = confirmPassword.value !== '';
      const matches = hasConfirmation && confirmPassword.value === value;
      matchMessage.classList.toggle('is-match', matches);
      matchMessage.classList.toggle('is-mismatch', hasConfirmation && !matches);
      matchMessage.textContent = !hasConfirmation
        ? 'Enter the new password again to confirm.'
        : matches ? 'Passwords match.' : 'Passwords do not match.';
      confirmPassword.setCustomValidity(hasConfirmation && !matches ? 'The new passwords do not match.' : '');
    }
  };

  const clearFieldError = (input) => {
    if (!(input instanceof HTMLInputElement)) return;
    input.removeAttribute('aria-invalid');
    const describedBy = (input.getAttribute('aria-describedby') || '').split(/\s+/);
    describedBy.forEach((id) => {
      const error = document.getElementById(id);
      if (!(error instanceof HTMLElement) || !error.classList.contains('account-field-error')) return;
      error.hidden = true;
      error.textContent = '';
    });
  };

  password.addEventListener('input', () => {
    clearFieldError(password);
    updatePasswordFeedback();
  });
  currentPassword?.addEventListener('input', () => {
    clearFieldError(currentPassword);
    updatePasswordFeedback();
  });
  confirmPassword?.addEventListener('input', () => {
    clearFieldError(confirmPassword);
    updatePasswordFeedback();
  });
  updatePasswordFeedback();

  document.querySelectorAll('[data-account-form]').forEach((form) => {
    form.addEventListener('input', (event) => {
      if (event.target instanceof HTMLInputElement) clearFieldError(event.target);
    });
    form.addEventListener('submit', (event) => {
      if (form.dataset.submitting === 'true') {
        event.preventDefault();
        return;
      }
      const button = form.querySelector('button[type="submit"]');
      if (!(button instanceof HTMLButtonElement)) return;
      form.dataset.submitting = 'true';
      button.disabled = true;
      button.setAttribute('aria-busy', 'true');
      button.dataset.originalLabel = button.textContent.trim();
      button.textContent = form.querySelector('[name="form_action"]')?.value === 'password' ? 'Updating…' : 'Saving…';
    });
  });

  const firstInvalid = document.querySelector('.account-field-error:not([hidden])');
  if (firstInvalid instanceof HTMLElement) {
    const input = document.querySelector('[aria-invalid="true"]');
    if (input instanceof HTMLInputElement) {
      requestAnimationFrame(() => {
        input.scrollIntoView({ behavior: 'smooth', block: 'center' });
        input.focus({ preventScroll: true });
      });
    }
  }
})();
