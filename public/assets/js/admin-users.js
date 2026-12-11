(() => {
  const search = document.querySelector('[data-team-search]');
  const roleFilter = document.querySelector('[data-team-role-filter]');
  const rows = [...document.querySelectorAll('[data-team-row]')];
  const emptyMessage = document.querySelector('[data-team-empty]');
  const dialog = document.querySelector('[data-role-confirm-dialog]');
  const confirmMessage = document.querySelector('[data-role-confirm-message]');
  const confirmButton = document.querySelector('[data-role-confirm]');
  const cancelButton = document.querySelector('[data-role-cancel]');
  let pendingForm = null;

  const applyFilters = () => {
    const query = (search?.value || '').trim().toLowerCase();
    const role = roleFilter?.value || 'all';
    let visible = 0;
    rows.forEach((row) => {
      const matches = row.dataset.name.includes(query) && (role === 'all' || row.dataset.role === role);
      row.hidden = !matches;
      if (matches) visible += 1;
    });
    if (emptyMessage) emptyMessage.hidden = visible > 0;
  };

  const restoreForm = (form) => {
    const role = form.querySelector('[data-user-role]');
    const active = form.elements.namedItem('is_active');
    if (role instanceof HTMLSelectElement) role.value = form.dataset.originalRole;
    if (active instanceof HTMLInputElement) active.checked = form.dataset.originalActive === '1';
  };

  const saveForm = async (form) => {
    const role = form.querySelector('[data-user-role]');
    const active = form.elements.namedItem('is_active');
    const row = form.closest('[data-team-row]');
    const status = row?.querySelector('.admin-user-status');
    if (!(role instanceof HTMLSelectElement) || !(active instanceof HTMLInputElement)) return;

    const formData = new FormData(form);
    const controls = [role, active];
    controls.forEach((control) => { control.disabled = true; });
    if (status) status.textContent = 'Saving account changes…';

    try {
      const response = await fetch(form.action || window.location.href, {
        method: 'POST',
        body: formData,
        credentials: 'same-origin',
      });
      const markup = await response.text();
      const documentResponse = new DOMParser().parseFromString(markup, 'text/html');
      const feedback = documentResponse.querySelector('.admin-flash');
      if (!response.ok || !feedback || feedback.classList.contains('is-error')) {
        throw new Error(feedback?.textContent.trim() || 'Account changes could not be saved. Please try again.');
      }

      const roleChanged = form.dataset.originalRole !== role.value;
      form.dataset.originalRole = role.value;
      form.dataset.originalActive = active.checked ? '1' : '0';
      if (row) row.dataset.role = role.value;

      const badge = form.querySelector('[data-user-role-badge]');
      if (badge) {
        badge.className = `admin-badge is-${role.value}`;
        badge.textContent = role.options[role.selectedIndex].text;
      }
      const activeLabel = row?.querySelector('.admin-switch-label > span:first-child');
      if (activeLabel) activeLabel.textContent = active.checked ? 'Active' : 'Inactive';
      if (status) status.textContent = roleChanged ? 'Role updated.' : 'Account status updated.';
      window.showAdminToast?.(roleChanged ? 'Role updated.' : 'Account status updated.', 'success');
      applyFilters();
    } catch (error) {
      restoreForm(form);
      if (status) status.textContent = error.message;
      window.showAdminToast?.(error.message, 'error');
    } finally {
      controls.forEach((control) => { control.disabled = false; });
    }
  };

  const closeConfirmation = (confirmed) => {
    if (!pendingForm) return;
    const form = pendingForm;
    pendingForm = null;
    if (dialog instanceof HTMLDialogElement && dialog.open) dialog.close();
    if (confirmed) {
      form.requestSubmit();
      return;
    }
    restoreForm(form);
    const status = form.closest('[data-team-row]')?.querySelector('.admin-user-status');
    if (status) status.textContent = '';
  };

  search?.addEventListener('input', applyFilters);
  // Typing narrows this page instantly; Enter or a role change searches every account on the server.
  roleFilter?.addEventListener('change', () => roleFilter.form?.requestSubmit());

  document.addEventListener('change', (event) => {
    const target = event.target instanceof HTMLInputElement || event.target instanceof HTMLSelectElement
      ? event.target
      : null;
    const form = target?.form;
    if (!target || !(form instanceof HTMLFormElement) || !form.matches('[data-user-form]')) return;

    const role = form.querySelector('[data-user-role]');
    const active = form.elements.namedItem('is_active');
    if (!(role instanceof HTMLSelectElement) || !(active instanceof HTMLInputElement)) return;

    const previousRole = form.dataset.originalRole;
    const previousActive = form.dataset.originalActive === '1';
    const changesAdminRole = previousRole !== role.value && (previousRole === 'admin' || role.value === 'admin');
    const changesAdminAccess = previousRole === 'admin' && previousActive !== active.checked;
    if (changesAdminRole || changesAdminAccess) {
      pendingForm = form;
      const name = form.closest('[data-team-row]')?.querySelector('[data-account-name]')?.textContent.trim() || 'this account';
      if (confirmMessage) {
        confirmMessage.textContent = changesAdminRole
          ? `Change ${name} from ${previousRole} to ${role.value}? Administrator accounts can manage store settings, menu items, and team access.`
          : `Change administrator access for ${name}? This may affect access to owner tools.`;
      }
      if (dialog instanceof HTMLDialogElement) dialog.showModal();
      confirmButton?.focus();
      return;
    }

    const status = form.closest('[data-team-row]')?.querySelector('.admin-user-status');
    if (status) status.textContent = 'Saving account changes…';
    form.requestSubmit();
  });

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-user-form]')) return;
    event.preventDefault();
    saveForm(form);
  });

  confirmButton?.addEventListener('click', () => closeConfirmation(true));
  cancelButton?.addEventListener('click', () => closeConfirmation(false));
  dialog?.addEventListener('cancel', () => {
    if (pendingForm) {
      const form = pendingForm;
      pendingForm = null;
      restoreForm(form);
    }
  });
  dialog?.addEventListener('click', (event) => {
    if (event.target === dialog) closeConfirmation(false);
  });
})();

// Add team member dialog, "Reset password" confirmation, and copying a temporary password.
(() => {
  const dialog = document.querySelector('[data-team-add-dialog]');
  const form = dialog?.querySelector('[data-team-add-form]');
  if (dialog instanceof HTMLDialogElement && form instanceof HTMLFormElement) {
    const open = () => {
      dialog.showModal();
      form.querySelector('input[name="name"]')?.focus();
    };
    document.querySelector('[data-team-add]')?.addEventListener('click', open);
    dialog.querySelector('[data-team-add-cancel]')?.addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    form.addEventListener('submit', (event) => {
      const role = form.querySelector('[data-team-add-role]');
      if (role instanceof HTMLSelectElement && role.value === 'admin'
        && !window.confirm('Create an administrator? Admins can change store settings, the menu, prices and team access.')) {
        event.preventDefault();
        return;
      }
      form.querySelector('button[type="submit"]')?.setAttribute('disabled', '');
    });
    if (dialog.dataset.open === '1') open(); // the server found a problem: show the form again with the entries kept
  }

  document.querySelectorAll('[data-team-confirm]').forEach((button) => {
    button.addEventListener('click', (event) => {
      if (!window.confirm(button.dataset.teamConfirm)) event.preventDefault();
    });
  });

  const copyButton = document.querySelector('[data-copy-password]');
  const password = document.querySelector('[data-temp-password]');
  if (copyButton && password) {
    copyButton.addEventListener('click', async () => {
      const text = password.textContent.trim();
      try {
        await navigator.clipboard.writeText(text);
      } catch {
        // Older browsers or plain http: select it so Ctrl+C works.
        const range = document.createRange();
        range.selectNodeContents(password);
        const selection = window.getSelection();
        selection?.removeAllRanges();
        selection?.addRange(range);
        window.showAdminToast?.('Press Ctrl+C to copy the selected password.', 'success');
        return;
      }
      copyButton.textContent = 'Copied';
      window.setTimeout(() => { copyButton.textContent = 'Copy'; }, 2000);
    });
  }
})();
