(() => {
  const form = document.querySelector('[data-inventory-form]');
  const message = document.querySelector('[data-inventory-message]');
  const drawer = document.querySelector('[data-stock-drawer]');
  const ingredientSelect = document.querySelector('#stock-ingredient');
  const search = document.querySelector('[data-inventory-search]');
  const statusFilter = document.querySelector('[data-inventory-status]');
  const emptyMessage = document.querySelector('[data-inventory-empty]');

  const filterRows = () => {
    const query = (search?.value || '').trim().toLowerCase();
    const status = statusFilter?.value || 'all';
    const rows = [...document.querySelectorAll('[data-inventory-row]')];
    let visibleCount = 0;
    rows.forEach((row) => {
      const visible = row.dataset.name.includes(query) && (status === 'all' || row.dataset.status === status);
      row.hidden = !visible;
      if (visible) visibleCount += 1;
    });
    if (emptyMessage) emptyMessage.hidden = visibleCount > 0;
  };

  search?.addEventListener('input', filterRows);
  statusFilter?.addEventListener('change', filterRows);
  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const openButton = target?.closest('[data-stock-open]');
    if (openButton && drawer instanceof HTMLDialogElement && ingredientSelect instanceof HTMLSelectElement) {
      ingredientSelect.value = openButton.dataset.ingredientId;
      openButton.closest('details')?.removeAttribute('open');
      drawer.showModal();
      ingredientSelect.focus();
      return;
    }
    if (target?.closest('[data-stock-close]') && drawer instanceof HTMLDialogElement) drawer.close();
  });
  drawer?.addEventListener('click', (event) => {
    if (event.target === drawer) drawer.close();
  });

  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const data = Object.fromEntries(new FormData(form).entries());
    data.ingredient_id = Number(data.ingredient_id);
    data.quantity = Number(data.quantity);
    const submitButton = form.querySelector('button[type="submit"], button:not([type])');
    if (submitButton instanceof HTMLButtonElement) {
      submitButton.disabled = true;
      submitButton.textContent = 'Saving…';
    }
    try {
      const response = await fetch('/api/inventory/adjust.php', { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':window.RiceMotoInventory.csrf}, body:JSON.stringify(data) });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'Could not save movement');
      message.textContent = `Saved. New stock: ${result.quantity.toFixed(3)}.`;
      message.className = 'admin-form-message is-success';
      setTimeout(() => location.reload(), 700);
    } catch (error) {
      message.textContent = error.message;
      message.className = 'admin-form-message is-error';
      if (submitButton instanceof HTMLButtonElement) {
        submitButton.disabled = false;
        submitButton.textContent = 'Save movement';
      }
    }
  });
})();

// Add ingredient / Edit name, alert level, cost (IngredientCatalogService::saveIngredient). A plain
// form post; this only opens the panel and fills it in for an edit.
(() => {
  const drawer = document.querySelector('[data-ingredient-drawer]');
  const form = drawer?.querySelector('[data-ingredient-form]');
  if (!(drawer instanceof HTMLDialogElement) || !form) return;
  const title = drawer.querySelector('[data-ingredient-title]');
  const unitField = drawer.querySelector('[data-ingredient-unit-field]');
  const open = (ingredient) => {
    form.reset();
    form.elements.ingredient_id.value = ingredient ? String(ingredient.id) : '';
    form.elements.name.value = ingredient ? ingredient.name : '';
    form.elements.low_stock_threshold.value = ingredient ? ingredient.low_stock_threshold : '0';
    form.elements.cost_per_unit.value = ingredient ? ingredient.cost_per_unit : '';
    if (ingredient) form.elements.unit.value = ingredient.unit;
    unitField.hidden = Boolean(ingredient);
    title.textContent = ingredient ? `Edit ${ingredient.name}` : 'Add ingredient';
    drawer.showModal();
    form.elements.name.focus();
  };
  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (target?.closest('[data-ingredient-open]')) { open(null); return; }
    const edit = target?.closest('[data-ingredient-edit]');
    if (edit) {
      edit.closest('details')?.removeAttribute('open');
      open(JSON.parse(edit.dataset.ingredientEdit));
      return;
    }
    if (target?.closest('[data-ingredient-close]')) drawer.close();
  });
  drawer.addEventListener('click', (event) => { if (event.target === drawer) drawer.close(); });
})();
