// Checkout (customer/checkout.php): the server prices the cart (quote), the customer pins a
// delivery address, applies a promo and places the order (cash or online payment).
import { escapeHtml as safe, escapeAttribute } from '../shared/html.js';
import { peso as cash } from '../shared/format.js';
import { postJson } from '../shared/api.js';
import { addToSavedCart, buildOrderItems, cartLineKey, clearSavedCart, lineOptionText, readCart } from './cart.js';
import { addressAt } from './address-lookup.js';
import { createDeliveryMap } from './delivery-map.js';
import { createFormErrors, phoneIsValid } from './form-errors.js';

const config = window.RiceMotoCheckout;
const form = document.querySelector('#checkout-form');
if (config && form) init(config, form);

function init(config, form) {
  let cart = readCart();
  let currentQuote = null;
  let quotePending = false;
  let quoteRequestId = 0;
  let quoteController = null;
  let isSubmitting = false;
  let appliedPromo = '';
  let outsideDeliveryArea = false;
  let coords = null;
  let reverseRequestId = 0;
  let addressTimer = null;
  const addedAddons = new Map();
  const orderTypeInputs = [...document.querySelectorAll('[data-order-type]')];
  const deliveryFields = document.querySelector('[data-delivery-fields]');
  const deliveryAddress = document.querySelector('#delivery-address');
  const locationButton = document.querySelector('[data-use-location]');
  const locationStatus = document.querySelector('[data-location-status]');
  const resolvedAddress = document.querySelector('[data-resolved-address]');
  const routeSummaries = [...document.querySelectorAll('[data-route-summary]')];
  const areaMessage = document.querySelector('[data-area-message]');
  const itemsContainer = document.querySelector('[data-checkout-items]');
  const addonsSection = document.querySelector('[data-checkout-addons]');
  const addonsList = document.querySelector('[data-addon-list]');
  const emptyNotice = document.querySelector('[data-empty-cart-notice]');
  const emptyPopular = document.querySelector('[data-empty-popular]');
  const summaryDetails = document.querySelector('[data-summary-details]');
  const promoInput = document.querySelector('#promo-code');
  const promoStatus = document.querySelector('[data-promo-status]');
  const submitReason = document.querySelector('[data-submit-reason]');
  const submitButtons = [...document.querySelectorAll('[data-place-order]')];
  const nameInput = document.querySelector('#customer-name');
  const phoneInput = document.querySelector('#customer-phone');
  const isStoreOpen = config.storeOpen === true;
  const errors = createFormErrors(form, document.querySelector('[data-checkout-error]'));

  const selectedOrderType = () => orderTypeInputs.find((input) => input.checked)?.value || 'delivery';
  const orderItems = () => buildOrderItems(cart, addedAddons);
  const setRouteSummary = (message) => {
    routeSummaries.forEach((element) => { element.textContent = message; });
  };
  const closedMessage = () => `The store is closed${config.storeHours ? ` (${config.storeHours})` : ''}.`;

  // ---- Rendering ----
  const renderLines = () => {
    if (!cart.length) {
      itemsContainer.innerHTML = '<p class="checkout-verifying">Your cart is empty. Browse the menu or add one of the popular dishes below.</p>';
      return;
    }
    if (!currentQuote) {
      itemsContainer.innerHTML = `<p class="checkout-verifying" role="status">${quotePending ? 'Verifying menu prices…' : 'Menu prices will appear after the server verifies your cart.'}</p>`;
      return;
    }
    itemsContainer.innerHTML = currentQuote.lines.map((line) => {
      const choices = lineOptionText(line);
      const image = line.image_url || '/assets/images/rice-moto-seal.png';
      return `<article class="checkout-line">
        <img src="${escapeAttribute(image)}" alt="" loading="lazy">
        <div><h3>${safe(line.name)}</h3><p>${choices ? `${safe(choices)} · ` : ''}Qty ${Number(line.quantity)}</p></div>
        <b>${cash(line.line_total)}</b>
      </article>`;
    }).join('');
  };

  const renderAddonCards = () => {
    if (!cart.length || !currentQuote) {
      addonsSection.hidden = true;
      addonsList.replaceChildren();
      return;
    }
    addonsSection.hidden = false;
    const items = orderItems();
    addonsList.innerHTML = cart.map((item, index) => {
      const lineKey = cartLineKey(item, index);
      const selected = new Set(items[index].addons);
      const available = config.addons.filter((addon) => !selected.has(Number(addon.id)));
      const choices = available.map((addon) => `<span class="checkout-addon-card">
        <span>${safe(addon.name)} · ${cash(addon.price)}</span>
        <button type="button" data-checkout-addon="${Number(addon.id)}" data-addon-line="${index}" aria-label="${escapeAttribute(`Add ${addon.name} to ${item.name}`)}">+</button>
      </span>`).join('');
      return `<div class="checkout-addon-item"><strong>Add to ${safe(item.name)}</strong><div class="checkout-line-addons">${choices || '<span class="checkout-field-help">No more add-ons available for this item.</span>'}</div><span class="sr-only" data-line-key="${escapeAttribute(lineKey)}"></span></div>`;
    }).join('');
  };

  const setSubmitState = () => {
    const type = selectedOrderType();
    const ready = isStoreOpen
      && cart.length > 0
      && !quotePending
      && !isSubmitting
      && currentQuote !== null
      && currentQuote.total !== null
      && !(type === 'delivery' && (currentQuote.delivery_fee === null || outsideDeliveryArea));
    const label = isSubmitting
      ? 'Placing order…'
      : currentQuote?.total !== null && currentQuote?.total !== undefined
        ? `Place order - ${cash(currentQuote.total)}`
        : type === 'delivery' && cart.length
          ? 'Place order - Pin address'
          : `Place order - ${cart.length ? 'Verifying…' : '₱0.00'}`;
    submitButtons.forEach((button) => {
      button.textContent = label;
      button.disabled = !ready;
      button.setAttribute('aria-busy', String(quotePending || isSubmitting));
    });

    if (!isStoreOpen) {
      submitReason.textContent = closedMessage();
    } else if (!cart.length) {
      submitReason.textContent = 'Add at least one menu item before placing your order.';
    } else if (quotePending) {
      submitReason.textContent = 'Verifying your item prices and checkout total securely.';
    } else if (outsideDeliveryArea) {
      submitReason.textContent = 'This address is outside the delivery area. Choose Pickup or Dine-in, or enter another address.';
    } else if (type === 'delivery' && currentQuote?.delivery_fee === null) {
      submitReason.textContent = 'Enter your address or pin a delivery location to calculate the fee.';
    } else {
      submitReason.textContent = '';
    }
  };

  const renderTotals = () => {
    deliveryMap.showRoute(selectedOrderType() === 'delivery' ? currentQuote : null, coords);
    const subtotal = document.querySelector('[data-subtotal]');
    const deliveryFee = document.querySelector('[data-delivery-fee]');
    const discountRow = document.querySelector('[data-discount-row]');
    const discount = document.querySelector('[data-discount]');
    const total = document.querySelector('[data-total]');
    const headerTotal = document.querySelector('[data-summary-header-total]');
    const stickyTotal = document.querySelector('[data-sticky-total]');

    if (!currentQuote) {
      subtotal.textContent = cart.length ? (quotePending ? 'Verifying…' : '—') : cash(0);
      deliveryFee.textContent = selectedOrderType() === 'delivery' ? 'Pin your address to see the delivery fee' : cash(0);
      discountRow.hidden = true;
      discount.textContent = '';
      total.textContent = cart.length ? '—' : cash(0);
      headerTotal.textContent = cart.length ? 'Verifying…' : cash(0);
      stickyTotal.textContent = cart.length ? 'Verifying…' : cash(0);
    } else {
      subtotal.textContent = cash(currentQuote.subtotal);
      deliveryFee.textContent = currentQuote.delivery_fee === null
        ? (selectedOrderType() === 'delivery' ? 'Pin your address to see the delivery fee' : cash(0))
        : cash(currentQuote.delivery_fee);
      discountRow.hidden = !(Number(currentQuote.discount) > 0);
      discount.textContent = `−${cash(currentQuote.discount)}`;
      total.textContent = currentQuote.total === null ? 'Pin address to calculate total' : cash(currentQuote.total);
      headerTotal.textContent = currentQuote.total === null ? 'Pin address' : cash(currentQuote.total);
      stickyTotal.textContent = currentQuote.total === null ? 'Pin address' : cash(currentQuote.total);

      if (selectedOrderType() !== 'delivery') {
        setRouteSummary('No delivery fee for Pickup or Dine-in.');
      } else if (currentQuote.distance_km !== null && currentQuote.duration_minutes !== null) {
        const low = Math.max(10, Math.floor(Number(currentQuote.duration_minutes) / 10) * 10);
        setRouteSummary(`${Number(currentQuote.distance_km).toFixed(1)} km · about ${low}–${low + 10} min · ${cash(currentQuote.delivery_fee)}`);
      } else if (!quotePending) {
        setRouteSummary('Pin your address to see the delivery fee.');
      }
    }
    renderLines();
    renderAddonCards();
    setSubmitState();
  };

  // ---- Quote: the server's prices, delivery fee and total for the current cart ----
  const invalidateQuote = () => {
    quoteRequestId += 1;
    quoteController?.abort();
    quoteController = null;
    quotePending = false;
    currentQuote = null;
    outsideDeliveryArea = false;
  };

  const requestQuote = async (promoCode = appliedPromo) => {
    if (!cart.length) {
      invalidateQuote();
      renderTotals();
      return null;
    }
    quoteController?.abort();
    quoteController = new AbortController();
    const controller = quoteController;
    const requestId = ++quoteRequestId;
    const type = selectedOrderType();
    const requestAddress = type === 'delivery' ? deliveryAddress.value.trim() : '';
    const requestCoords = type === 'delivery' ? coords : null;
    quotePending = true;
    currentQuote = null;
    renderTotals();
    try {
      const data = await postJson('/api/checkout/quote.php', {
        items: orderItems(),
        order_type: type,
        promo_code: promoCode || '',
        delivery_address: requestAddress,
        delivery_lat: requestCoords?.lat ?? null,
        delivery_lng: requestCoords?.lng ?? null,
      }, config.csrf, { fallbackError: 'Could not verify the checkout total', signal: controller.signal });
      if (requestId !== quoteRequestId) return null;
      currentQuote = data.quote;
      outsideDeliveryArea = false;
      if (type === 'delivery' && requestAddress === deliveryAddress.value.trim()) {
        const quoteLat = Number(data.quote.delivery_lat);
        const quoteLng = Number(data.quote.delivery_lng);
        if (data.quote.delivery_lat !== null && data.quote.delivery_lng !== null && Number.isFinite(quoteLat) && Number.isFinite(quoteLng)) {
          coords = { lat: quoteLat, lng: quoteLng };
          if (data.quote.delivery_address) {
            deliveryAddress.value = data.quote.delivery_address;
            resolvedAddress.textContent = data.quote.delivery_address;
          }
          deliveryMap.setPin(coords, 16, data.quote.distance_km === null);
        }
      }
      renderTotals();
      return currentQuote;
    } catch (error) {
      if (error.name === 'AbortError' || requestId !== quoteRequestId) return null;
      currentQuote = null;
      quotePending = false;
      outsideDeliveryArea = /outside our service area|outside the .*delivery area/i.test(error.message);
      if (outsideDeliveryArea) {
        areaMessage.textContent = error.message;
        areaMessage.hidden = false;
        setRouteSummary(error.message);
      } else if (selectedOrderType() === 'delivery' && deliveryAddress.value.trim()) {
        setRouteSummary(error.message);
      }
      renderTotals();
      throw error;
    } finally {
      if (requestId === quoteRequestId) {
        quotePending = false;
        quoteController = null;
        renderTotals();
      }
    }
  };
  const requoteQuietly = () => requestQuote(appliedPromo).catch((error) => setRouteSummary(error.message));

  // ---- Delivery location: map pin, address lookup, "Use my location" ----
  const reverseGeocode = async (point) => {
    const requestId = ++reverseRequestId;
    locationStatus.textContent = 'Looking up the address for this pin…';
    try {
      const address = await addressAt(point);
      if (requestId !== reverseRequestId) return;
      deliveryAddress.value = address.slice(0, 500);
      resolvedAddress.textContent = address;
      locationStatus.textContent = 'Address found. Review it before placing your order.';
      areaMessage.hidden = true;
      await requestQuote(appliedPromo);
    } catch (error) {
      if (requestId !== reverseRequestId) return;
      console.error('Address lookup failed for the selected delivery pin.', error);
      locationStatus.textContent = 'We could not look up this address. You can type your address instead.';
      resolvedAddress.textContent = 'Address lookup unavailable. Enter the address above to continue.';
      if (deliveryAddress.value.trim()) {
        try {
          await requestQuote(appliedPromo);
        } catch (quoteError) {
          setRouteSummary(quoteError.message);
        }
      }
    }
  };

  /** A new pin from the map, the dragged pin or the device location: look up its address. */
  const usePin = async (point, statusText, { zoom = 16, moveMap = true } = {}) => {
    coords = point;
    deliveryAddress.value = '';
    resolvedAddress.textContent = statusText;
    if (moveMap) deliveryMap.setPin(coords, zoom);
    invalidateQuote();
    renderTotals();
    await reverseGeocode(coords);
  };

  const deliveryMap = createDeliveryMap({
    store: config.store,
    statusLabel: locationStatus,
    onMapClick(point) {
      areaMessage.hidden = true;
      usePin(point, 'Pin selected. Looking up the address…');
    },
    onPinDragged(point) {
      usePin(point, 'Pin moved. Looking up the new address…', { moveMap: false });
    },
  });

  const setOrderType = () => {
    const delivery = selectedOrderType() === 'delivery';
    deliveryFields.hidden = !delivery;
    if (!delivery) {
      coords = null;
      areaMessage.hidden = true;
    }
    invalidateQuote();
    renderTotals();
    requoteQuietly();
    if (delivery) deliveryMap.refreshSize();
  };

  [nameInput, phoneInput, deliveryAddress].forEach((input) => {
    input.addEventListener('input', () => errors.clear(input));
  });

  // ---- Promo code ----
  const setPromoMessage = (message, isError = false) => {
    promoStatus.textContent = message;
    promoStatus.classList.toggle('is-error', isError);
  };

  const applyPromo = async () => {
    const code = promoInput.value.trim().toUpperCase();
    if (!code) {
      appliedPromo = '';
      setPromoMessage('Enter a promo code to apply.', true);
      promoInput.focus();
      try {
        await requestQuote('');
      } catch (error) {
        setRouteSummary(error.message);
      }
      return;
    }
    try {
      const quote = await requestQuote(code);
      if (!quote) return;
      appliedPromo = code;
      setPromoMessage(Number(quote.discount) > 0 ? `${code} applied · ${cash(quote.discount)} off.` : `${code} applied.`);
    } catch (error) {
      appliedPromo = '';
      setPromoMessage(error.message, true);
      try {
        await requestQuote('');
      } catch (quoteError) {
        console.error('Could not refresh the checkout estimate after rejecting a promo.', quoteError);
      }
    }
  };

  // ---- Cart changes on this page ----
  document.querySelector('[data-edit-cart]')?.addEventListener('click', () => {
    document.querySelector('[data-cart-open]')?.click();
  });
  document.querySelectorAll('[data-checkout-quick-add]').forEach((button) => {
    button.addEventListener('click', () => {
      try {
        const item = JSON.parse(button.dataset.checkoutQuickAdd);
        if (window.RiceMotoCart?.add) window.RiceMotoCart.add(item, 1, [], 'regular');
        else addToSavedCart(cart, item);
      } catch (error) {
        console.error('Could not add the featured item to the cart.', error);
      }
    });
  });
  addonsList?.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-checkout-addon]') : null;
    if (!button) return;
    const index = Number(button.dataset.addonLine);
    const item = cart[index];
    if (!item) return;
    const key = cartLineKey(item, index);
    const selected = addedAddons.get(key) || [];
    selected.push(Number(button.dataset.checkoutAddon));
    addedAddons.set(key, [...new Set(selected)]);
    requoteQuietly();
  });

  orderTypeInputs.forEach((input) => input.addEventListener('change', setOrderType));
  promoInput.addEventListener('input', () => {
    appliedPromo = '';
    setPromoMessage('');
    window.clearTimeout(addressTimer);
    addressTimer = window.setTimeout(() => {
      requestQuote('').catch((error) => setRouteSummary(error.message));
    }, 500);
  });
  document.querySelector('[data-apply-promo]')?.addEventListener('click', applyPromo);

  deliveryAddress.addEventListener('input', () => {
    errors.clear(deliveryAddress);
    coords = null;
    resolvedAddress.textContent = 'Checking this address…';
    locationStatus.textContent = 'We’ll check this address and estimate the delivery route.';
    areaMessage.hidden = true;
    invalidateQuote();
    renderTotals();
    window.clearTimeout(addressTimer);
    const value = deliveryAddress.value.trim();
    if (value.length < 5 || selectedOrderType() !== 'delivery') {
      setRouteSummary('Enter a complete address to see the delivery fee.');
      return;
    }
    addressTimer = window.setTimeout(async () => {
      try {
        const quote = await requestQuote(appliedPromo);
        if (quote && quote.delivery_lat !== null) {
          locationStatus.textContent = 'Address pinned and delivery estimate updated.';
        }
      } catch (error) {
        locationStatus.textContent = 'We could not verify that address. You can edit it or pin a location on the map.';
        setRouteSummary(error.message);
      }
    }, 1200);
  });

  locationButton?.addEventListener('click', async () => {
    if (!navigator.geolocation) {
      locationStatus.textContent = 'Location is not supported. You can type your address instead.';
      return;
    }
    if (window.isSecureContext === false) {
      locationStatus.textContent = 'Location access needs HTTPS or localhost. You can type your address instead.';
      return;
    }
    locationButton.disabled = true;
    locationButton.textContent = 'Finding location…';
    locationStatus.textContent = 'Requesting your current location…';
    try {
      const position = await new Promise((resolve, reject) => {
        navigator.geolocation.getCurrentPosition(resolve, reject, {
          enableHighAccuracy: true,
          maximumAge: 60000,
          timeout: 15000,
        });
      });
      await usePin({ lat: position.coords.latitude, lng: position.coords.longitude }, 'Location found. Looking up the address…', { zoom: 17 });
    } catch (error) {
      const messages = {
        1: 'Location permission was denied. You can type your address instead or pin it on the map.',
        2: 'Your location is unavailable right now. You can type your address instead.',
        3: 'Finding your location timed out. You can type your address instead.',
      };
      locationStatus.textContent = messages[error.code] || 'Unable to get your location. You can type your address instead.';
    } finally {
      locationButton.disabled = false;
      locationButton.textContent = 'Use my location';
    }
  });

  // ---- Place order ----
  /** Checks the form before sending. Returns false (and shows why) when something is missing. */
  const formIsReady = (type, legalAcceptance) => {
    if (!nameInput.value.trim()) {
      errors.set(nameInput, 'Enter your name.');
      errors.focus(nameInput);
      return false;
    }
    if (!phoneIsValid(phoneInput.value)) {
      errors.set(phoneInput, 'Enter a valid Philippine mobile number in 09XX or +63 format.');
      errors.focus(phoneInput);
      return false;
    }
    if (!cart.length) {
      errors.showForm('Your cart is empty. Add a meal before placing an order.');
      emptyNotice.hidden = false;
      return false;
    }
    if (!isStoreOpen) {
      errors.showForm(closedMessage());
      return false;
    }
    if (type === 'delivery' && !deliveryAddress.value.trim()) {
      errors.set(deliveryAddress, 'Enter your delivery address.');
      errors.focus(deliveryAddress);
      return false;
    }
    if (!legalAcceptance.checked) {
      errors.set(legalAcceptance, 'Please accept the Privacy Notice and Terms to place your order.');
      errors.focus(legalAcceptance);
      return false;
    }
    if (promoInput.value.trim() && promoInput.value.trim().toUpperCase() !== appliedPromo) {
      setPromoMessage('Apply this promo code before placing your order.', true);
      document.querySelector('[data-apply-promo]').focus();
      return false;
    }
    return true;
  };

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (isSubmitting) return;
    errors.clearAll();
    const legalAcceptance = document.querySelector('#legal-acceptance');
    const type = selectedOrderType();
    if (!formIsReady(type, legalAcceptance)) return;

    isSubmitting = true;
    setSubmitState();
    try {
      // Price once more right before ordering, so the total shown is the total charged.
      const quote = await requestQuote(appliedPromo);
      if (!quote || quote.total === null || (type === 'delivery' && quote.delivery_fee === null)) {
        throw new Error('Pin or verify your delivery address to calculate the total.');
      }
      let data;
      try {
        data = await postJson('/api/orders/create.php', {
          items: orderItems(),
          order_type: type,
          payment_method: document.querySelector('input[name="payment_method"]:checked').value,
          customer_name: nameInput.value.trim(),
          customer_phone: phoneInput.value.trim(),
          accept_legal: legalAcceptance.checked,
          delivery_address: type === 'delivery' ? quote.delivery_address : '',
          delivery_lat: type === 'delivery' ? quote.delivery_lat : null,
          delivery_lng: type === 'delivery' ? quote.delivery_lng : null,
          promo_code: appliedPromo,
          landmark_instructions: type === 'delivery' ? document.querySelector('#landmark-instructions').value.trim() : '',
          notes: document.querySelector('#order-notes').value.trim(),
        }, config.csrf, { fallbackError: 'Could not place your order. Please try again.' });
      } catch (error) {
        if (error.field === 'customer_phone') errors.set(phoneInput, error.message);
        throw error;
      }
      clearSavedCart();
      cart = [];
      addedAddons.clear();
      window.dispatchEvent(new Event('riceMotoCartUpdated'));
      // Pay online: continue on PayMongo's page, which brings the customer back to Track Order.
      if (typeof data.payment_url === 'string' && data.payment_url.startsWith('https://')) {
        window.location.href = data.payment_url;
        return;
      }
      window.location.href = data.tracking_url || `/customer/orders.php?number=${encodeURIComponent(data.order_number)}`;
    } catch (error) {
      errors.showForm(error.message || 'Could not place your order. Please try again.', true);
      if (error.field === 'customer_phone') errors.focus(phoneInput);
    } finally {
      isSubmitting = false;
      setSubmitState();
    }
  });

  window.addEventListener('riceMotoCartUpdated', () => {
    cart = readCart();
    currentQuote = null;
    outsideDeliveryArea = false;
    emptyNotice.hidden = cart.length > 0;
    emptyPopular.hidden = cart.length > 0;
    renderTotals();
    requoteQuietly();
  });

  const summaryViewport = window.matchMedia('(max-width: 768px)');
  summaryDetails.open = !summaryViewport.matches;
  summaryViewport.addEventListener('change', (event) => {
    summaryDetails.open = !event.matches;
  });

  emptyNotice.hidden = cart.length > 0;
  emptyPopular.hidden = cart.length > 0;
  renderTotals();
  if (cart.length) requestQuote('').catch((error) => setRouteSummary(error.message));
}
