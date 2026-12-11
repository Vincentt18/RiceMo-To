(() => {
  const search = document.querySelector('[data-menu-search]');
  const categoryFilter = document.querySelector('[data-menu-category-filter]');
  const cards = [...document.querySelectorAll('[data-menu-item-card]')];
  const emptyMessage = document.querySelector('[data-menu-empty]');
  const addDialog = document.querySelector('[data-menu-add-dialog]');
  const categoryList = document.querySelector('[data-category-list]');
  const categoryNote = document.querySelector('[data-category-order-note]');
  let draggedCategory = null;

  const applyMenuFilters = () => {
    const query = (search?.value || '').trim().toLowerCase();
    const category = categoryFilter?.value || 'all';
    let visible = 0;
    cards.forEach((card) => {
      const cardCategory = card.dataset.category === '0' ? 'uncategorized' : card.dataset.category;
      const matches = card.dataset.name.includes(query) && (category === 'all' || cardCategory === category);
      card.hidden = !matches;
      if (matches) visible += 1;
    });
    if (emptyMessage) emptyMessage.hidden = visible > 0;
  };

  const openDialog = (dialog) => {
    if (!(dialog instanceof HTMLDialogElement)) return;
    dialog.showModal();
    dialog.querySelector('input:not([type="hidden"]), select, textarea, button')?.focus();
  };

  const categoryIds = () => [...(categoryList?.querySelectorAll('[data-category-item]') || [])]
    .map((item) => item.dataset.categoryId);
  let savedCategoryOrder = categoryIds().join(',');
  let categorySaveTimer = null;
  let categorySaving = Promise.resolve();

  const restoreCategoryOrder = (ids) => {
    if (!categoryList) return;
    const items = new Map([...categoryList.querySelectorAll('[data-category-item]')].map((item) => [item.dataset.categoryId, item]));
    ids.split(',').forEach((id) => { if (items.has(id)) categoryList.appendChild(items.get(id)); });
  };

  const saveCategoryOrder = async () => {
    const order = categoryIds();
    const key = order.join(',');
    if (!categoryList || key === savedCategoryOrder) return;
    const body = new FormData();
    body.set('csrf_token', categoryList.dataset.csrf || '');
    body.set('action', 'reorder_categories');
    order.forEach((id) => body.append('category_order[]', id));
    if (categoryNote) categoryNote.textContent = 'Saving category order…';
    try {
      const response = await fetch(window.location.pathname, { method: 'POST', body, credentials: 'same-origin' });
      const markup = await response.text();
      const feedback = new DOMParser().parseFromString(markup, 'text/html').querySelector('[data-menu-feedback]');
      if (!response.ok || feedback?.dataset.feedbackType !== 'success') {
        throw new Error(feedback?.textContent.trim() || 'Category order could not be saved. Please try again.');
      }
      savedCategoryOrder = key;
      if (categoryNote) categoryNote.textContent = 'Category order saved. Customers now see categories in this order.';
      window.showAdminToast?.('Category order saved.', 'success');
    } catch (error) {
      restoreCategoryOrder(savedCategoryOrder);
      if (categoryNote) categoryNote.textContent = 'The last change was not saved, so the previous order was restored.';
      window.showAdminToast?.(error.message, 'error');
    }
  };

  // Wait briefly so several quick arrow clicks are saved as one request,
  // and never run two saves at the same time.
  const markCategoryOrderChanged = () => {
    window.clearTimeout(categorySaveTimer);
    categorySaveTimer = window.setTimeout(() => {
      categorySaving = categorySaving.then(saveCategoryOrder);
    }, 600);
  };

  search?.addEventListener('input', applyMenuFilters);
  categoryFilter?.addEventListener('change', applyMenuFilters);

  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;

    const addButton = target.closest('[data-menu-add-open]');
    if (addButton) {
      openDialog(addDialog);
      return;
    }

    const editButton = target.closest('[data-menu-edit-open]');
    if (editButton) {
      openDialog(document.getElementById(editButton.dataset.menuEditOpen));
      return;
    }

    const closeButton = target.closest('[data-menu-dialog-close]');
    if (closeButton) closeButton.closest('dialog')?.close();
  });

  document.querySelectorAll('.admin-modal-dialog').forEach((dialog) => {
    dialog.addEventListener('click', (event) => {
      if (event.target === dialog) dialog.close();
    });
  });

  document.querySelectorAll('[data-menu-image-url]').forEach((input) => {
    const form = input.closest('form');
    const image = form?.querySelector('[data-menu-image-preview]');
    const updatePreview = () => {
      if (!(image instanceof HTMLImageElement)) return;
      const fallback = '/assets/images/rice-moto-seal.png';
      image.closest('.admin-image-preview')?.classList.remove('has-error');
      image.src = input.value.trim() || fallback;
    };
    input.addEventListener('input', updatePreview);
    image?.addEventListener('error', () => image.closest('.admin-image-preview')?.classList.add('has-error'));
    image?.addEventListener('load', () => image.closest('.admin-image-preview')?.classList.remove('has-error'));

    // Preview a chosen photo before it is uploaded, and check it in the browser
    // first (the server checks it again).
    const fileInput = form?.querySelector('[data-menu-image-file]');
    let objectUrl = null;
    fileInput?.addEventListener('change', () => {
      if (objectUrl) URL.revokeObjectURL(objectUrl);
      objectUrl = null;
      const file = fileInput.files?.[0];
      fileInput.setCustomValidity('');
      if (!file) { updatePreview(); return; }
      if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
        fileInput.setCustomValidity('Choose a JPG, PNG, or WebP image.');
      } else if (file.size > 5 * 1024 * 1024) {
        fileInput.setCustomValidity('Choose an image under 5 MB.');
      }
      if (!fileInput.checkValidity()) { fileInput.reportValidity(); return; }
      if (image instanceof HTMLImageElement) {
        objectUrl = URL.createObjectURL(file);
        image.closest('.admin-image-preview')?.classList.remove('has-error');
        image.src = objectUrl;
      }
    });
  });

  document.querySelectorAll('[data-menu-availability]').forEach((form) => {
    const toggle = form.querySelector('[data-menu-availability-toggle]');
    const status = form.querySelector('.admin-availability-status');
    if (!(toggle instanceof HTMLInputElement) || !status) return;
    form.dataset.currentAvailable = toggle.checked ? '1' : '0';

    toggle.addEventListener('change', async () => {
      const previous = form.dataset.currentAvailable === '1';
      const next = toggle.checked;
      // Build the request BEFORE disabling the switch: browsers leave disabled
      // fields out of FormData, which made "on" save as "off".
      const body = new FormData(form);
      if (next) body.set('is_available', '1');
      else body.delete('is_available');
      toggle.disabled = true;
      status.textContent = 'Saving availability…';

      try {
        const response = await fetch(form.getAttribute('action') || window.location.href, {
          method: 'POST',
          body,
          credentials: 'same-origin',
        });
        const markup = await response.text();
        const documentResponse = new DOMParser().parseFromString(markup, 'text/html');
        const feedback = documentResponse.querySelector('[data-menu-feedback]');
        if (!response.ok || feedback?.dataset.feedbackType !== 'success') {
          throw new Error(feedback?.textContent.trim() || 'Availability could not be saved. Please try again.');
        }

        form.dataset.currentAvailable = next ? '1' : '0';
        status.textContent = next ? 'Shown to customers' : 'Hidden from customers';
        window.showAdminToast?.('Availability updated.', 'success');
      } catch (error) {
        toggle.checked = previous;
        status.textContent = previous ? 'Shown to customers' : 'Hidden from customers';
        window.showAdminToast?.(error.message, 'error');
      } finally {
        toggle.disabled = false;
      }
    });
  });

  const moveCategory = (item, direction) => {
    const sibling = direction === 'up' ? item.previousElementSibling : item.nextElementSibling;
    if (!sibling || !categoryList) return;
    if (direction === 'up') categoryList.insertBefore(item, sibling);
    else categoryList.insertBefore(sibling, item);
    markCategoryOrderChanged();
  };

  categoryList?.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const button = target?.closest('[data-category-move]');
    const item = button?.closest('[data-category-item]');
    if (button && item) moveCategory(item, button.dataset.categoryMove);
  });

  categoryList?.addEventListener('dragstart', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    draggedCategory = target?.closest('[data-category-item]') || null;
    if (!draggedCategory || !event.dataTransfer) return;
    draggedCategory.classList.add('is-dragging');
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', draggedCategory.textContent.trim());
  });

  categoryList?.addEventListener('dragover', (event) => {
    if (!draggedCategory) return;
    const target = event.target instanceof Element ? event.target : null;
    const overCategory = target?.closest('[data-category-item]');
    if (!overCategory || overCategory === draggedCategory) return;
    event.preventDefault();
    const rect = overCategory.getBoundingClientRect();
    const insertAfter = event.clientY > rect.top + rect.height / 2;
    categoryList.insertBefore(draggedCategory, insertAfter ? overCategory.nextSibling : overCategory);
  });

  categoryList?.addEventListener('dragend', () => {
    if (!draggedCategory) return;
    draggedCategory.classList.remove('is-dragging');
    draggedCategory = null;
    markCategoryOrderChanged();
  });
})();
