// Admin Reports page: period picker, "show all items", and print.
(() => {
  const form = document.querySelector('[data-report-form]');
  if (!form) return;
  const range = form.querySelector('[data-report-range]');
  const custom = form.querySelector('[data-report-custom]');

  // Dates are only used with "Custom dates"; choosing a preset shows that report straight away.
  const syncCustom = () => {
    const isCustom = range.value === 'custom';
    custom.hidden = !isCustom;
    custom.querySelectorAll('input').forEach((input) => { input.disabled = !isCustom; });
  };
  range.addEventListener('change', () => {
    syncCustom();
    if (range.value !== 'custom') form.requestSubmit();
    else custom.querySelector('input')?.focus();
  });
  custom.querySelectorAll('input').forEach((input) => input.addEventListener('change', () => { range.value = 'custom'; }));
  syncCustom();

  // Best sellers: show the top 10, with a button for the rest.
  const extras = [...document.querySelectorAll('[data-report-extra]')];
  const showAll = document.querySelector('[data-report-show-all]');
  if (showAll && extras.length) {
    const label = showAll.textContent;
    const setExpanded = (expanded) => {
      extras.forEach((row) => { row.hidden = !expanded; });
      showAll.setAttribute('aria-expanded', String(expanded));
      showAll.textContent = expanded ? 'Show top 10 only' : label;
    };
    showAll.hidden = false;
    setExpanded(false);
    showAll.addEventListener('click', () => setExpanded(showAll.getAttribute('aria-expanded') !== 'true'));
  }

  document.querySelector('[data-report-print]')?.addEventListener('click', () => window.print());
})();
