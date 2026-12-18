(() => {
  const menuToggle = document.querySelector('[data-menu-toggle]');
  const menu = document.querySelector('[data-menu]');
  const navTabs = document.querySelector('[data-nav-tabs]');
  const navIndicator = navTabs?.querySelector('[data-nav-indicator]');
  const navLinks = navTabs ? [...navTabs.querySelectorAll('[data-nav-tab]')] : [];
  const normalizedPath = (url) => url.pathname.endsWith('/') ? `${url.pathname}index.php` : url.pathname;
  const currentUrl = new URL(window.location.href);
  const navSections = navLinks.reduce((sections, link) => {
    const target = new URL(link.href);
    if (target.hash && normalizedPath(target) === normalizedPath(currentUrl)) {
      const section = document.getElementById(target.hash.slice(1));
      if (section) sections.push({ link, section });
    }
    return sections;
  }, []);
  const setMobileMenuOpen = (open) => {
    menu?.classList.toggle('open', open);
    menuToggle?.setAttribute('aria-expanded', String(open));
    menuToggle?.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    if (menuToggle) menuToggle.textContent = open ? '×' : '☰';
  };
  const findCurrentNavLink = () => {
    const current = new URL(window.location.href);
    const samePathLinks = navLinks.filter((link) => normalizedPath(new URL(link.href)) === normalizedPath(current));
    return samePathLinks.find((link) => {
      const target = new URL(link.href);
      return current.hash && target.hash === current.hash;
    }) || samePathLinks.find((link) => !new URL(link.href).hash) || null;
  };
  const positionNavIndicator = (link) => {
    if (!link || !navIndicator || !navTabs) return;
    const linkRect = link.getBoundingClientRect();
    const tabsRect = navTabs.getBoundingClientRect();
    navIndicator.style.width = `${linkRect.width}px`;
    navIndicator.style.height = `${linkRect.height}px`;
    navIndicator.style.transform = `translate(${linkRect.left - tabsRect.left}px, ${linkRect.top - tabsRect.top}px)`;
  };
  const setActiveNavLink = (link, animate = true) => {
    if (!link) return;
    navLinks.forEach((navLink) => {
      const active = navLink === link;
      navLink.classList.toggle('is-active', active);
      if (active) navLink.setAttribute('aria-current', new URL(navLink.href).hash ? 'location' : 'page');
      else navLink.removeAttribute('aria-current');
    });
    positionNavIndicator(link);
    if (animate) navIndicator?.classList.add('is-positioned');
  };
  if (navTabs) {
    const homeLink = navLinks.find((link) => {
      const target = new URL(link.href);
      return !target.hash && normalizedPath(target) === normalizedPath(currentUrl);
    }) || null;
    let scrollFramePending = false;
    const updateActiveNavSection = () => {
      if (!navSections.length) return;
      const headerHeight = document.querySelector('.site-nav')?.getBoundingClientRect().height || 0;
      const activationLine = headerHeight + (window.innerHeight - headerHeight) / 2;
      let activeLink = homeLink;
      let activeSectionTop = -Infinity;
      navSections.forEach(({ link, section }) => {
        const sectionTop = section.getBoundingClientRect().top;
        if (sectionTop <= activationLine && sectionTop > activeSectionTop) {
          activeLink = link;
          activeSectionTop = sectionTop;
        }
      });
      if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2) {
        const lastSection = navSections.reduce((last, current) => {
          const sectionTop = current.section.getBoundingClientRect().top;
          return sectionTop > last.sectionTop
            ? { link: current.link, sectionTop }
            : last;
        }, { link: activeLink, sectionTop: activeSectionTop });
        activeLink = lastSection.link;
      }
      if (activeLink) setActiveNavLink(activeLink);
    };
    const scheduleScrollSpy = () => {
      if (scrollFramePending) return;
      scrollFramePending = true;
      requestAnimationFrame(() => {
        scrollFramePending = false;
        updateActiveNavSection();
      });
    };
    const currentNavLink = findCurrentNavLink();
    if (currentNavLink) {
      setActiveNavLink(currentNavLink, false);
      requestAnimationFrame(() => navIndicator?.classList.add('is-positioned'));
    }
    navTabs.addEventListener('click', (event) => {
      const link = event.target instanceof Element ? event.target.closest('[data-nav-tab]') : null;
      if (!link || !navTabs.contains(link)) return;
      setActiveNavLink(link);
      if (window.matchMedia('(max-width: 1280px)').matches) {
        setMobileMenuOpen(false);
      }
    });
    const repositionActiveLink = () => positionNavIndicator(navTabs.querySelector('[aria-current]'));
    window.addEventListener('hashchange', () => {
      setActiveNavLink(findCurrentNavLink());
      scheduleScrollSpy();
    });
    window.addEventListener('popstate', () => setActiveNavLink(findCurrentNavLink()));
    window.addEventListener('scroll', scheduleScrollSpy, { passive: true });
    window.addEventListener('resize', () => {
      repositionActiveLink();
      scheduleScrollSpy();
    });
    window.addEventListener('load', scheduleScrollSpy, { once: true });
    scheduleScrollSpy();
  }
  menuToggle?.addEventListener('click', () => {
    if (!menu) return;
    const open = !menu.classList.contains('open');
    setMobileMenuOpen(open);
    if (open) requestAnimationFrame(() => positionNavIndicator(navTabs?.querySelector('[aria-current]')));
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !menu?.classList.contains('open')) return;
    setMobileMenuOpen(false);
    menuToggle?.focus();
  });

  const customerAccountMenus = [...document.querySelectorAll('[data-customer-account]')];
  customerAccountMenus.forEach((accountMenu) => {
    const summary = accountMenu.querySelector('summary');
    const menuItems = () => [...accountMenu.querySelectorAll('[role="menuitem"]')];
    accountMenu.addEventListener('toggle', () => {
      summary?.setAttribute('aria-expanded', String(accountMenu.open));
    });
    accountMenu.addEventListener('keydown', (event) => {
      const items = menuItems();
      const currentIndex = items.indexOf(document.activeElement);
      if (event.key === 'Escape' && accountMenu.open) {
        event.preventDefault();
        accountMenu.open = false;
        summary?.focus();
        return;
      }
      if (event.key === 'Tab' && accountMenu.open) {
        window.setTimeout(() => {
          if (!accountMenu.contains(document.activeElement)) accountMenu.open = false;
        }, 0);
        return;
      }
      if (event.target === summary && ['ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault();
        accountMenu.open = true;
        requestAnimationFrame(() => (event.key === 'ArrowDown' ? items[0] : items[items.length - 1])?.focus());
        return;
      }
      if (!accountMenu.open || currentIndex < 0) return;
      let nextIndex = currentIndex;
      if (event.key === 'ArrowDown') nextIndex = (currentIndex + 1) % items.length;
      else if (event.key === 'ArrowUp') nextIndex = (currentIndex - 1 + items.length) % items.length;
      else if (event.key === 'Home') nextIndex = 0;
      else if (event.key === 'End') nextIndex = items.length - 1;
      else return;
      event.preventDefault();
      items[nextIndex]?.focus();
    });
  });
  document.addEventListener('click', (event) => {
    customerAccountMenus.forEach((accountMenu) => {
      if (accountMenu.open && !accountMenu.contains(event.target)) {
        accountMenu.open = false;
      }
    });
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    customerAccountMenus.forEach((accountMenu) => {
      if (!accountMenu.open) return;
      accountMenu.open = false;
      accountMenu.querySelector('summary')?.focus();
    });
  });

  const passwordToggle = document.querySelector('[data-password-toggle]');
  passwordToggle?.addEventListener('click', () => {
    const input = document.getElementById(passwordToggle.getAttribute('aria-controls'));
    if (!(input instanceof HTMLInputElement)) return;
    const showPassword = input.type === 'password';
    input.type = showPassword ? 'text' : 'password';
    passwordToggle.textContent = showPassword ? 'Hide' : 'Show';
    passwordToggle.setAttribute('aria-label', showPassword ? 'Hide password' : 'Show password');
    passwordToggle.setAttribute('aria-pressed', String(showPassword));
  });

  const registrationForm = document.querySelector('[data-registration-form]');
  const registrationError = document.querySelector('[data-registration-error]');
  if (registrationError instanceof HTMLElement) {
    requestAnimationFrame(() => registrationError.focus());
  }
  registrationForm?.addEventListener('submit', (event) => {
    const submitButton = event.submitter instanceof HTMLButtonElement
      ? event.submitter
      : registrationForm.querySelector('button[type="submit"]');
    if (!(submitButton instanceof HTMLButtonElement)) return;
    submitButton.disabled = true;
    submitButton.setAttribute('aria-busy', 'true');
    submitButton.textContent = 'Creating account...';
  });

  const cartKey = 'riceMotoCartSession';
  try {
    localStorage.removeItem('riceMotoCart');
  } catch {}
  const readCart = () => {
    try {
      const items = JSON.parse(sessionStorage.getItem(cartKey) || '[]');
      return Array.isArray(items) ? items.filter((item) => item && Number.isFinite(Number(item.id)) && Number(item.quantity) > 0) : [];
    } catch { return []; }
  };
  const cartDrawer = document.querySelector('[data-cart-drawer]');
  const cartScrim = document.querySelector('[data-cart-scrim]');
  const cartLines = document.querySelector('[data-cart-lines]');
  const cartEmptyDialog = document.querySelector('[data-cart-empty-dialog]');
  const checkoutLink = document.querySelector('[data-cart-checkout]');
  const cartNotice = document.querySelector('[data-cart-added]');
  const escapeHtml = (value) => { const el=document.createElement('span');el.textContent=value??'';return el.innerHTML; };
  const formatPrice = (value) => `₱${Number(value || 0).toFixed(2)}`;
  const lineSignature = (item) => `${(item.addons || []).map((addon) => Number(addon.id)).sort((a, b) => a - b).join(',')}:${item.spice || 'regular'}`;
  const emptyCartMarkup = `<div class="cart-empty-state"><svg viewBox="0 0 48 48" aria-hidden="true" focusable="false"><path d="M12 25h24l-3 13H15l-3-13Z"></path><path d="M8 22h32M18 17c-2-2 2-4 0-7m7 7c-2-2 2-4 0-7m7 7c-2-2 2-4 0-7"></path></svg><p>Your cart is waiting for something delicious.</p><a class="cart-empty-browse" href="/index.php#menu">Browse the menu</a><section class="cart-popular" data-cart-popular hidden><h3>Popular dishes</h3><div data-cart-popular-list></div></section></div>`;
  let undoState = null;
  let undoTimer = null;
  let cartOpenTrigger = null;
  let cartClosing = false;
  let cartCloseTimer = null;
  let noticeTimer = null;
  const saveCart = (items) => {
    sessionStorage.setItem(cartKey, JSON.stringify(items));
    window.dispatchEvent(new Event('riceMotoCartUpdated'));
  };
  const addCartItem = (item, quantity = 1, addons = [], spice = 'regular') => {
    const qty = Math.max(1, Math.min(50, Number(quantity) || 1));
    const normalizedAddons = (addons || []).map((addon) => ({
      id: Number(addon.id), name: String(addon.name || ''), price: Number(addon.price || 0),
    }));
    const signature = `${normalizedAddons.map((addon) => addon.id).sort((a, b) => a - b).join(',')}:${spice || 'regular'}`;
    const cart = readCart();
    const found = cart.find((line) => Number(line.id) === Number(item.id) && (line.signature || lineSignature(line)) === signature);
    if (found) {
      found.quantity = Math.min(50, Math.max(1, Number(found.quantity) || 1) + qty);
    } else {
      cart.push({
        ...item,
        id: Number(item.id),
        quantity: qty,
        addons: normalizedAddons,
        spice: spice || 'regular',
        signature,
      });
    }
    saveCart(cart);
    window.dispatchEvent(new CustomEvent('riceMotoItemAdded', { detail: { name: item.name } }));
  };
  const populatePopularItems = () => {
    const popular = cartLines?.querySelector('[data-cart-popular]');
    const popularList = popular?.querySelector('[data-cart-popular-list]');
    if (!popular || !popularList) return;
    const menuButtons = [...document.querySelectorAll('[data-customize-item]')];
    const featured = menuButtons.filter((button) => button.dataset.featured === '1');
    const choices = (featured.length ? featured : menuButtons).slice(0, 3);
    popular.hidden = choices.length === 0;
    popularList.replaceChildren();
    choices.forEach((source) => {
      const item = JSON.parse(source.dataset.customizeItem);
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'cart-popular-add';
      button.dataset.cartQuickAdd = JSON.stringify(item);
      button.setAttribute('aria-label', `Quick add ${item.name}`);
      button.innerHTML = `<span>${escapeHtml(item.name)}</span><b>Quick add · ${formatPrice(item.price)}</b>`;
      popularList.appendChild(button);
    });
  };
  const renderCart = () => {
    const items = readCart();
    const itemCount = items.reduce((sum, item) => sum + Math.max(0, Number(item.quantity) || 0), 0);
    const subtotal = items.reduce((sum, item) => {
      const extras = (item.addons || []).reduce((total, addon) => total + (Number(addon.price) || 0), 0);
      return sum + ((Number(item.price) || 0) + extras) * (Number(item.quantity) || 0);
    }, 0);
    document.querySelectorAll('[data-cart-total], [data-cart-grand-total]').forEach((el) => { el.textContent = formatPrice(subtotal); });
    document.querySelectorAll('[data-cart-item-count]').forEach((el) => { el.textContent = `${itemCount} ${itemCount === 1 ? 'item' : 'items'}`; });
    cartDrawer?.classList.toggle('is-empty', items.length === 0);
    if (checkoutLink) checkoutLink.hidden = items.length === 0;
    if (!cartLines) return;
    const linesMarkup = items.map((item, index) => {
      const quantity = Math.max(1, Number(item.quantity) || 1);
      const extras = (item.addons || []).map((addon) => addon.name).filter(Boolean);
      const spiceLabel = item.spice === 'extra-hot' ? 'Spicy (extra hot)' : item.spice === 'mild' ? 'Mild' : '';
      const choices = [...extras, spiceLabel].filter(Boolean).join(' · ') || 'No extras';
      const unitPrice = (Number(item.price) || 0) + (item.addons || []).reduce((sum, addon) => sum + (Number(addon.price) || 0), 0);
      const image = item.image || '/assets/images/rice-moto-seal.png';
      return `<article class="cart-item" data-cart-item="${index}"><img class="cart-item-image" src="${escapeHtml(image)}" alt=""><div class="cart-item-details"><h3>${escapeHtml(item.name)}</h3><p class="cart-item-choices">${escapeHtml(choices)}</p><div class="cart-item-controls"><div class="quantity-stepper"><button type="button" data-cart-quantity="-1" data-cart-index="${index}" aria-label="Decrease ${escapeHtml(item.name)} quantity">−</button><span aria-live="polite">${quantity}</span><button type="button" data-cart-quantity="1" data-cart-index="${index}" aria-label="Increase ${escapeHtml(item.name)} quantity">+</button></div><b class="cart-item-total">Line total ${formatPrice(unitPrice * quantity)}</b></div></div><button class="cart-item-remove" type="button" data-cart-remove="${index}" aria-label="Remove ${escapeHtml(item.name)} from cart">×</button></article>`;
    }).join('');
    const undoMarkup = undoState ? `<div class="cart-undo" role="status">Item removed. <button type="button" data-cart-undo>Undo</button></div>` : '';
    cartLines.innerHTML = `${items.length ? linesMarkup : emptyCartMarkup}${undoMarkup}`;
    populatePopularItems();
  };
  // Sticky cart bar on phones (cart-drawer.php, cart-dialog.css): shown once the cart has items.
  const cartBar = document.querySelector('[data-cart-bar]');
  const syncCartBar = (count) => {
    if (!cartBar) return;
    const items = readCart();
    const total = items.reduce((sum, item) => sum + ((Number(item.price) || 0) + (item.addons || []).reduce((extra, addon) => extra + (Number(addon.price) || 0), 0)) * (Number(item.quantity) || 0), 0);
    const label = `${count} ${count === 1 ? 'item' : 'items'}`;
    cartBar.hidden = count < 1;
    document.documentElement.classList.toggle('has-cart-bar', count > 0);
    cartBar.querySelector('[data-cart-bar-count]').textContent = label;
    cartBar.querySelector('[data-cart-bar-total]').textContent = formatPrice(total);
    cartBar.querySelector('[data-cart-bar-open]').setAttribute('aria-label', `View cart, ${label}, ${formatPrice(total)}`);
  };
  const syncCount = () => {
    const count = readCart().reduce((sum, item) => sum + Number(item.quantity || 0), 0);
    document.querySelectorAll('[data-cart-count]').forEach((el) => {
      el.textContent = String(count);
      el.hidden = count < 1;
    });
    document.querySelectorAll('[data-cart-open]').forEach((button) => {
      button.setAttribute('aria-label', `Open cart, ${count} ${count === 1 ? 'item' : 'items'}`);
    });
    renderCart();
    syncCartBar(count);
  };
  syncCount();
  window.addEventListener('riceMotoCartUpdated', syncCount);
  window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    syncCount();
    window.dispatchEvent(new Event('riceMotoCartUpdated'));
  });
  window.RiceMotoCart = {
    read: readCart,
    save: saveCart,
    add: addCartItem,
  };
  window.addEventListener('riceMotoItemAdded', (event) => {
    document.querySelectorAll('[data-cart-count]').forEach((el) => {
      el.classList.remove('cart-count-pulse');
      void el.offsetWidth;
      el.classList.add('cart-count-pulse');
    });
    if (!cartNotice) return;
    cartNotice.textContent = `${event.detail?.name || 'Item'} added to cart`;
    cartNotice.hidden = false;
    window.clearTimeout(noticeTimer);
    noticeTimer = window.setTimeout(() => { cartNotice.hidden = true; }, 2000);
  });
  const openCart = (event) => {
    if (!cartDrawer) return;
    // The "added to cart" notice would cover the drawer's checkout button.
    window.clearTimeout(noticeTimer);
    if (cartNotice) cartNotice.hidden = true;
    window.clearTimeout(cartCloseTimer);
    cartClosing = false;
    if (window.gsap) gsap.killTweensOf(cartDrawer);
    cartOpenTrigger = event?.currentTarget || document.querySelector('[data-cart-open]');
    renderCart();
    cartDrawer.classList.add('open');
    cartDrawer.setAttribute('aria-hidden','false');
    cartScrim?.classList.add('open');
    document.body.classList.add('cart-open');
    if (window.gsap) gsap.fromTo(cartDrawer,{x:'100%'},{x:0,duration:.32,ease:'power2.out'});
    cartDrawer.querySelector('[data-cart-close]')?.focus({ preventScroll: true });
  };
  const closeCart = (afterClose, restoreFocus = true) => {
    if (!cartDrawer) {
      afterClose?.();
      return;
    }
    if (cartClosing) return;
    cartClosing = true;
    let finished = false;
    const finish = () => {
      if (finished) return;
      finished = true;
      window.clearTimeout(cartCloseTimer);
      cartClosing = false;
      cartDrawer.classList.remove('open');
      cartDrawer.setAttribute('aria-hidden','true');
      cartScrim?.classList.remove('open');
      document.body.classList.remove('cart-open');
      if (window.gsap) gsap.set(cartDrawer,{clearProps:'transform'});
      if (restoreFocus) cartOpenTrigger?.focus({ preventScroll: true });
      afterClose?.();
    };
    if (window.gsap && cartDrawer.classList.contains('open')) {
      gsap.killTweensOf(cartDrawer);
      gsap.to(cartDrawer,{x:'100%',duration:.24,ease:'power1.in',onComplete:finish});
      cartCloseTimer = window.setTimeout(finish, 350);
    } else finish();
  };
  document.querySelector('[data-cart-open]')?.addEventListener('click', openCart);
  document.querySelector('[data-cart-bar-open]')?.addEventListener('click', openCart);
  document.querySelector('[data-cart-close]')?.addEventListener('click', () => closeCart());
  cartScrim?.addEventListener('click', () => closeCart());
  const browseMenu = (link, event) => {
    const target = new URL(link.href, window.location.href);
    const menuSection = document.querySelector('#menu');
    const samePageMenu = target.origin === window.location.origin
      && target.pathname === window.location.pathname
      && target.search === window.location.search
      && target.hash === '#menu'
      && menuSection !== null;

    if (cartEmptyDialog?.open) cartEmptyDialog.close();
    if (!samePageMenu) {
      closeCart();
      return;
    }

    event.preventDefault();
    closeCart(() => {
      if (window.location.hash !== target.hash) window.history.pushState(null, '', target.hash);
      menuSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, false);
  };
  cartLines?.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const link = target?.closest('.cart-empty-browse');
    if (link && cartLines.contains(link)) {
      browseMenu(link, event);
      return;
    }
    const quickAdd = target?.closest('[data-cart-quick-add]');
    if (quickAdd) {
      addCartItem(JSON.parse(quickAdd.dataset.cartQuickAdd), 1, [], 'regular');
      return;
    }
    if (target?.closest('[data-cart-undo]') && undoState) {
      window.clearTimeout(undoTimer);
      const items = readCart();
      items.splice(Math.min(undoState.index, items.length), 0, undoState.item);
      undoState = null;
      saveCart(items);
      return;
    }
    const removeButton = target?.closest('[data-cart-remove]');
    if (removeButton) {
      const items = readCart();
      const index = Number(removeButton.dataset.cartRemove);
      if (!Number.isInteger(index) || !items[index]) return;
      undoState = { item: items.splice(index, 1)[0], index };
      window.clearTimeout(undoTimer);
      undoTimer = window.setTimeout(() => { undoState = null; renderCart(); }, 5000);
      saveCart(items);
      return;
    }
    const quantityButton = target?.closest('[data-cart-quantity]');
    if (quantityButton) {
      const items = readCart();
      const index = Number(quantityButton.dataset.cartIndex);
      const item = items[index];
      if (!item) return;
      const nextQuantity = Number(item.quantity) + Number(quantityButton.dataset.cartQuantity);
      if (nextQuantity < 1) {
        undoState = { item: items.splice(index, 1)[0], index };
        window.clearTimeout(undoTimer);
        undoTimer = window.setTimeout(() => { undoState = null; renderCart(); }, 5000);
      } else {
        item.quantity = Math.min(50, nextQuantity);
      }
      saveCart(items);
    }
  });
  cartDrawer?.querySelector('.cart-drawer-browse')?.addEventListener('click', (event) => {
    browseMenu(event.currentTarget, event);
  });
  cartEmptyDialog?.querySelector('.cart-empty-browse')?.addEventListener('click', (event) => {
    browseMenu(event.currentTarget, event);
  });
  checkoutLink?.addEventListener('click', (event) => {
    if (readCart().some((item) => Number(item.quantity) > 0)) return;
    event.preventDefault();
    cartEmptyDialog?.showModal();
  });
  window.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !cartDrawer?.classList.contains('open') || cartEmptyDialog?.open) return;
    event.preventDefault();
    event.stopPropagation();
    closeCart();
  }, true);
  document.addEventListener('keydown', (event) => {
    if (!cartDrawer?.classList.contains('open') || cartEmptyDialog?.open) return;
    if (event.key !== 'Tab') return;
    const focusable = [...cartDrawer.querySelectorAll('a[href], button:not([disabled]):not([hidden])')]
      .filter((element) => element.offsetParent !== null);
    if (!focusable.length) return;
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !cartEmptyDialog?.open) return;
    event.preventDefault();
    cartEmptyDialog.close();
  });
  cartEmptyDialog?.querySelector('[data-cart-empty-close]')?.addEventListener('click', () => cartEmptyDialog.close());
  cartEmptyDialog?.addEventListener('click', (event) => { if (event.target === cartEmptyDialog) cartEmptyDialog.close(); });

  const faqToggles = [...document.querySelectorAll('[data-faq-toggle]')];
  faqToggles.forEach((button) => {
    const panelId = button.getAttribute('aria-controls');
    const panel = panelId ? document.getElementById(panelId) : null;
    const item = button.closest('[data-faq-item]');
    if (!panel || !item) return;
    button.addEventListener('click', () => {
      const open = button.getAttribute('aria-expanded') !== 'true';
      if (open) {
        faqToggles.forEach((otherButton) => {
          if (otherButton === button) return;
          const otherPanelId = otherButton.getAttribute('aria-controls');
          const otherPanel = otherPanelId ? document.getElementById(otherPanelId) : null;
          const otherItem = otherButton.closest('[data-faq-item]');
          if (!otherPanel || !otherItem) return;
          otherButton.setAttribute('aria-expanded', 'false');
          otherPanel.setAttribute('aria-hidden', 'true');
          otherPanel.inert = true;
          otherItem.classList.remove('is-open');
        });
      }
      button.setAttribute('aria-expanded', String(open));
      panel.setAttribute('aria-hidden', String(!open));
      panel.inert = !open;
      item.classList.toggle('is-open', open);
    });
  });

  const widget = document.querySelector('[data-chat-widget]');
  const panel = document.querySelector('[data-chat-panel]');
  const toggle = document.querySelector('[data-chat-toggle]');
  const close = document.querySelector('[data-chat-close]');
  const messages = document.querySelector('[data-chat-messages]');
  const form = document.querySelector('[data-chat-form]');
  let chatHideTimer = 0;
  const setChatOpen = (open) => {
    if (!panel || !toggle) return;
    window.clearTimeout(chatHideTimer);
    if (open) {
      panel.hidden = false;
      void panel.offsetWidth; // let the open transition run after un-hiding
    } else {
      chatHideTimer = window.setTimeout(() => { panel.hidden = true; }, 420);
    }
    widget?.classList.toggle('is-open', open);
    panel.classList.toggle('is-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Close support chat' : 'Open support chat');
    if (open) close?.focus();
    else toggle.focus();
  };
  const addMessage = (text, own) => {
    if (!messages) return;
    messages.classList.remove('is-empty');
    const p = document.createElement('p');
    p.className = own ? 'chat-user' : 'chat-bot';
    p.textContent = text;
    messages.appendChild(p);
    messages.scrollTop = messages.scrollHeight;
  };
  const send = async (text) => {
    addMessage(text, true);
    try {
      const response = await fetch('/api/chatbot/query.php', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ message: text })
      });
      const data = await response.json();
      addMessage(data.reply || data.error || 'Please try again in a moment.', false);
      showSuggestions(data.suggestions);
    } catch { addMessage('I could not connect just now. Please try again.', false); }
  };
  // Each answer can suggest follow-up questions; they replace the chips under the messages.
  const chips = widget?.querySelector('.chat-chips');
  function showSuggestions(list) {
    if (!chips || !Array.isArray(list) || !list.length) return;
    chips.replaceChildren(...list.slice(0, 4).map((label) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = String(label);
      button.addEventListener('click', () => send(String(label)));
      return button;
    }));
  }
  toggle?.addEventListener('click', () => {
    if (panel) setChatOpen(!panel.classList.contains('is-open'));
  });
  close?.addEventListener('click', () => setChatOpen(false));
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && panel?.classList.contains('is-open')) setChatOpen(false);
  });
  widget?.querySelectorAll('[data-chat-suggest]').forEach((button) => button.addEventListener('click', () => send(button.dataset.chatSuggest)));
  form?.addEventListener('submit', (event) => {
    event.preventDefault();
    const input = form.elements.message;
    if (!input) return;
    const text = input.value.trim();
    if (text) { input.value = ''; send(text); }
  });

  document.querySelectorAll('[data-add-item]').forEach((button) => button.addEventListener('click', () => {
    const item = JSON.parse(button.dataset.addItem);
    window.RiceMotoCart.add(item, 1, [], 'regular');
    const label = button.querySelector('[data-add-label]');
    const originalLabel = label ? label.textContent : button.textContent;
    const setLabel = (text) => {
      if (label) label.textContent = text;
      else button.textContent = text;
    };
    setLabel('Added ✓');
    setTimeout(() => { setLabel(originalLabel); }, 1000);
  }));

  const normalizeTime = (value) => {
    if (typeof value !== 'string') return null;
    const match = value.trim().match(/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/);
    if (!match) return null;
    const h = Number(match[1]);
    const m = Number(match[2]);
    const s = Number(match[3] || '0');
    if (h < 0 || h > 23 || m < 0 || m > 59 || s < 0 || s > 59) return null;
    return h * 3600 + m * 60 + s;
  };

  const formatClockTime = (seconds) => {
    if (seconds == null) return '';
    const h24 = Math.floor(seconds / 3600) % 24;
    const m = Math.floor((seconds % 3600) / 60);
    const suffix = h24 >= 12 ? 'PM' : 'AM';
    let h12 = h24 % 12;
    if (h12 === 0) h12 = 12;
    return `${h12}:${String(m).padStart(2, '0')} ${suffix}`;
  };

  const updateStoreStatuses = () => {
    const elements = document.querySelectorAll('[data-store-status]');
    if (!elements.length) return;
    const now = new Date();
    const nowSeconds = now.getHours() * 3600 + now.getMinutes() * 60 + now.getSeconds();
    elements.forEach((el) => {
      const manual = el.dataset.manualOpen;
      const open = normalizeTime(el.dataset.openTime || '');
      const close = normalizeTime(el.dataset.closeTime || '');
      let text = 'Status unavailable';
      let prefix = '⚪ ';
      if (manual !== '') {
        const manuallyOpen = manual === '1';
        if (!manuallyOpen) {
          text = 'Not accepting orders';
          prefix = '🔴 ';
        } else if (open == null || close == null) {
          text = 'Accepting orders';
          prefix = '🟢 ';
        } else {
          let within;
          if (open === close) within = true;
          else if (close > open) within = nowSeconds >= open && nowSeconds < close;
          else within = nowSeconds >= open || nowSeconds < close;
          if (within) {
            text = `Open now · Closes at ${formatClockTime(close)}`;
            prefix = '🟢 ';
          } else {
            text = `Closed now · Opens at ${formatClockTime(open)}`;
            prefix = '🔴 ';
          }
        }
      }
      el.textContent = prefix + text;
    });
  };

  updateStoreStatuses();
  setInterval(updateStoreStatuses, 30000);
})();

