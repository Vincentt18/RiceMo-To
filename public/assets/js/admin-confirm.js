(() => {
  const dialog = document.querySelector("[data-delete-dialog]");
  const title = dialog?.querySelector("#delete-dialog-title");
  const message = dialog?.querySelector("#delete-dialog-message");
  const cancelButton = dialog?.querySelector("[data-delete-cancel]");
  const confirmButton = dialog?.querySelector("[data-delete-confirm]");

  if (!dialog || !title || !message || !cancelButton || !confirmButton) return;

  let pendingForm = null;

  document.querySelectorAll("[data-delete-trigger]").forEach((button) => {
    button.addEventListener("click", () => {
      const form = button.closest("form");
      if (!form) return;

      pendingForm = form;
      title.textContent = button.dataset.deleteTitle || "Confirm deletion?";
      message.textContent = button.dataset.deleteMessage || "This action cannot be undone.";
      dialog.showModal();
    });
  });

  cancelButton.addEventListener("click", () => dialog.close());
  dialog.addEventListener("click", (event) => {
    if (event.target === dialog) dialog.close();
  });
  dialog.addEventListener("close", () => {
    pendingForm = null;
  });
  confirmButton.addEventListener("click", () => {
    const form = pendingForm;
    if (!form) {
      dialog.close();
      return;
    }

    pendingForm = null;
    dialog.close();
    form.requestSubmit();
  });
})();
