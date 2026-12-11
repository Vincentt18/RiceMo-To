(() => {
  const form = document.querySelector('[data-verification-form]');
  const row = form?.querySelector('[data-otp-row]');
  const valueInput = form?.querySelector('[data-otp-value]');
  const inputs = [...(form?.querySelectorAll('[data-otp-digit]') || [])];
  const resetButton = form?.querySelector('[data-otp-reset]');

  if (form && row && valueInput && inputs.length === 6 && resetButton) {
    row.hidden = false;
    valueInput.disabled = false;
    resetButton.hidden = false;
    inputs.forEach((input) => {
      input.disabled = false;
    });

    const syncValue = () => {
      valueInput.value = inputs.map((input) => input.value).join('');
    };

    const put = (from, text, clear = false) => {
      const digits = String(text).replace(/\D/g, '').slice(0, inputs.length - from);
      if (!digits) return;
      if (clear) inputs.forEach((input) => {
        input.value = '';
      });
      [...digits].forEach((digit, offset) => {
        inputs[from + offset].value = digit;
      });
      syncValue();
      inputs[Math.min(from + digits.length, inputs.length - 1)].focus();
    };

    inputs.forEach((input, index) => {
      input.addEventListener('focus', () => input.select());
      input.addEventListener('input', () => {
        const digits = input.value.replace(/\D/g, '').slice(0, inputs.length - index);
        input.value = '';
        if (digits) put(index, digits);
        else syncValue();
      });
      input.addEventListener('paste', (event) => {
        event.preventDefault();
        put(0, event.clipboardData.getData('text'), true);
      });
      input.addEventListener('keydown', (event) => {
        if (event.key === 'Backspace' && !input.value && index > 0) {
          inputs[index - 1].value = '';
          syncValue();
          inputs[index - 1].focus();
        } else if (event.key === 'ArrowLeft' && index > 0) {
          event.preventDefault();
          inputs[index - 1].focus();
        } else if (event.key === 'ArrowRight' && index < inputs.length - 1) {
          event.preventDefault();
          inputs[index + 1].focus();
        }
      });
    });

    resetButton.addEventListener('click', () => {
      inputs.forEach((input) => {
        input.value = '';
      });
      syncValue();
      inputs[0].focus();
    });

    form.addEventListener('submit', syncValue);
  }

  const resendButton = document.querySelector('[data-resend-button]');
  const countdown = document.querySelector('[data-resend-countdown]');
  if (!resendButton || !countdown) return;

  let remaining = Number(resendButton.dataset.resendSeconds || 0);
  const updateCountdown = () => {
    resendButton.disabled = remaining > 0;
    countdown.textContent = remaining > 0
      ? `You can request another code in ${remaining} seconds.`
      : 'You can resend the code now.';
    if (remaining > 0) {
      remaining -= 1;
      window.setTimeout(updateCountdown, 1000);
    }
  };
  updateCountdown();
})();
