(() => {
  const dialog = document.querySelector('[data-signout-dialog]');
  const cancelButton = dialog?.querySelector('[data-signout-cancel]');
  const confirmButton = dialog?.querySelector('[data-signout-confirm]');
  if (!dialog || !cancelButton || !confirmButton || typeof dialog.showModal !== 'function') return;

  let pendingForm = null;
  let confirmedForm = null;

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;

    const action = new URL(form.action, window.location.href);
    if (action.origin !== window.location.origin || action.pathname !== '/logout.php') return;
    if (confirmedForm === form) {
      confirmedForm = null;
      return;
    }

    event.preventDefault();
    pendingForm = form;
    dialog.showModal();
  });

  cancelButton.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
  dialog.addEventListener('close', () => {
    pendingForm = null;
  });
  confirmButton.addEventListener('click', () => {
    const form = pendingForm;
    pendingForm = null;
    dialog.close();
    if (!form?.isConnected) return;

    confirmedForm = form;
    form.requestSubmit();
    confirmedForm = null;
  });
})();
