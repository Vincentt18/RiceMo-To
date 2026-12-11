// Admin Staff & attendance page: confirmations, person filter, and the add / correct entry dialog.
(() => {
  // "Time in" / "Time out" for someone else: ask first.
  document.querySelectorAll('[data-staff-confirm]').forEach((button) => {
    button.addEventListener('click', (event) => {
      if (!window.confirm(button.dataset.staffConfirm)) event.preventDefault();
    });
  });

  // Picking a person shows their timesheet straight away.
  const personFilter = document.querySelector('[data-staff-person-filter]');
  personFilter?.addEventListener('change', () => personFilter.form?.requestSubmit());

  const dialog = document.querySelector('[data-staff-dialog]');
  const form = dialog?.querySelector('[data-staff-form]');
  if (!(dialog instanceof HTMLDialogElement) || !form) return;
  const title = form.querySelector('[data-staff-dialog-title]');
  const action = form.querySelector('[data-staff-action]');
  const shiftId = form.querySelector('[data-staff-shift-id]');
  const personField = form.querySelector('[data-staff-person-field]');
  const person = form.querySelector('[data-staff-person]');
  const personName = form.querySelector('[data-staff-person-name]');
  const timeIn = form.querySelector('[data-staff-in]');
  const timeOut = form.querySelector('[data-staff-out]');
  const reason = form.querySelector('[data-staff-reason]');
  const remove = form.querySelector('[data-staff-delete]');
  const submit = form.querySelector('button[type="submit"]');

  // The page may have been open a while: times up to "now" must stay allowed.
  const nowLocal = () => {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', {
      timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).formatToParts(new Date()).map((part) => [part.type, part.value]));
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
  };

  const open = ({ id = '', userId = '', name = '', inValue = '', outValue = '' } = {}) => {
    const editing = id !== '';
    title.textContent = editing ? `Correct ${name}’s entry` : 'Add missed entry';
    action.value = 'save_entry';
    shiftId.value = id;
    person.value = userId;
    personField.hidden = editing;
    personName.hidden = !editing;
    personName.textContent = editing ? name : '';
    timeIn.value = inValue;
    timeOut.value = outValue;
    reason.value = '';
    timeIn.max = timeOut.max = nowLocal();
    remove.hidden = !editing;
    submit.disabled = false;
    dialog.showModal();
    (editing ? timeIn : person).focus();
  };

  document.querySelector('[data-staff-add]')?.addEventListener('click', () => {
    const filtered = personFilter?.value || '';
    open({ userId: filtered });
  });
  document.querySelectorAll('[data-staff-edit]').forEach((button) => {
    button.addEventListener('click', () => open({
      id: button.dataset.shiftId || '',
      userId: button.dataset.userId || '',
      name: button.dataset.name || '',
      inValue: button.dataset.in || '',
      outValue: button.dataset.out || '',
    }));
  });

  form.querySelector('[data-staff-cancel]')?.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });

  remove.addEventListener('click', () => {
    if (!reason.reportValidity()) return;
    if (!window.confirm('Delete this entry? Its hours will no longer count.')) return;
    action.value = 'delete_entry';
    submit.disabled = true;
    form.submit(); // skips the time checks: only the reason matters for a delete
  });

  form.addEventListener('submit', (event) => {
    if (timeOut.value && timeIn.value && timeOut.value <= timeIn.value) {
      event.preventDefault();
      timeOut.setCustomValidity('Time out must be after time in.');
      timeOut.reportValidity();
      return;
    }
    submit.disabled = true; // no double entries from a double click
  });
  timeOut.addEventListener('input', () => timeOut.setCustomValidity(''));
  timeIn.addEventListener('input', () => timeOut.setCustomValidity(''));
})();
