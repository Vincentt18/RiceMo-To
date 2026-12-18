(() => {
  const cards = [...document.querySelectorAll('[data-menu-grid] .food-card')];
  let active = 'all';
  const search = document.querySelector('[data-menu-search]');
  const suggestions = document.querySelector('[data-menu-suggestions]');
  const emptyState = document.querySelector('[data-menu-empty]');
  const searchAllButton = document.querySelector('[data-menu-search-all]');
  let suggestionItems = [];
  let suggestionIndex = -1;

  // "See full menu": with All meals and no search, show only the first few dishes (4 on phones,
  // 8 = two rows on wider screens) until the button is pressed. A category or a search shows
  // every match.
  const more = document.querySelector('[data-menu-more]');
  const moreButton = document.querySelector('[data-menu-more-toggle]');
  const moreCount = document.querySelector('[data-menu-more-count]');
  const wide = window.matchMedia('(min-width: 640px)');
  const previewSize = () => (wide.matches ? 8 : 4);
  let expanded = false;

  const filter = () => {
    const query = (search?.value || '').trim().toLowerCase();
    const matches = cards.filter((card) => {
      const categoryMatches = active === 'all' || card.dataset.category === active;
      const textMatches = card.dataset.name.includes(query) || card.textContent.toLowerCase().includes(query);
      return categoryMatches && textMatches;
    });
    const canShorten = active === 'all' && !query && matches.length > previewSize();
    const limit = canShorten && !expanded ? previewSize() : matches.length;
    cards.forEach((card) => {
      const position = matches.indexOf(card);
      card.classList.toggle('hidden', position === -1 || position >= limit);
    });
    emptyState?.classList.toggle('hidden', matches.length > 0);
    searchAllButton?.classList.toggle('hidden', active === 'all');
    if (more && moreButton) {
      more.hidden = !canShorten;
      moreButton.textContent = expanded ? 'Show less' : `See full menu (${matches.length} dishes)`;
      moreButton.setAttribute('aria-expanded', String(expanded));
      if (moreCount) moreCount.textContent = expanded ? `Showing all ${matches.length} dishes` : `Showing ${limit} of ${matches.length} dishes`;
    }
    // Cards that were hidden had no position for their scroll-in animation yet.
    window.ScrollTrigger?.refresh();
  };

  moreButton?.addEventListener('click', () => {
    expanded = !expanded;
    filter();
    if (!expanded) document.querySelector('#menu')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
  wide.addEventListener?.('change', filter);
  filter();

  const closeSuggestions = () => {
    if (!suggestions) return;
    suggestions.classList.add('hidden');
    suggestions.replaceChildren();
    suggestionItems = [];
    suggestionIndex = -1;
    search?.setAttribute('aria-expanded', 'false');
    search?.removeAttribute('aria-activedescendant');
  };

  const chooseSuggestion = (card) => {
    if (!search || !card) return;
    const name = card.querySelector('h3')?.textContent.trim() || card.dataset.name;
    search.value = name;
    filter();
    closeSuggestions();
    card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  };

  const updateSuggestions = () => {
    if (!search || !suggestions) return;
    const query = search.value.trim().toLowerCase();
    if (!query) {
      closeSuggestions();
      return;
    }

    const matches = cards
      .filter((card) => active === 'all' || card.dataset.category === active)
      .map((card) => ({
        card,
        name: card.querySelector('h3')?.textContent.trim() || card.dataset.name,
      }))
      .filter((item) => item.name.toLowerCase().includes(query) || cardDescription(item.card).includes(query))
      .sort((a, b) => {
        const aName = a.name.toLowerCase();
        const bName = b.name.toLowerCase();
        const aStarts = aName.startsWith(query);
        const bStarts = bName.startsWith(query);
        if (aStarts !== bStarts) return aStarts ? -1 : 1;
        return aName.localeCompare(bName);
      })
      .slice(0, 6);

    suggestions.replaceChildren();
    suggestionItems = matches;
    suggestionIndex = -1;
    search.removeAttribute('aria-activedescendant');

    if (!matches.length) {
      closeSuggestions();
      return;
    }

    matches.forEach((item, index) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.id = `menu-search-option-${index}`;
      button.className = 'menu-search-suggestion';
      button.setAttribute('role', 'option');
      button.setAttribute('aria-selected', 'false');

      const name = document.createElement('span');
      name.className = 'menu-search-suggestion-name';
      name.textContent = item.name;

      const category = document.createElement('span');
      category.className = 'menu-search-suggestion-category';
      category.textContent = item.card.dataset.category || 'Menu';

      button.append(name, category);
      button.addEventListener('mousedown', (event) => event.preventDefault());
      button.addEventListener('click', () => chooseSuggestion(item.card));
      suggestions.appendChild(button);
    });

    suggestions.classList.remove('hidden');
    search.setAttribute('aria-expanded', 'true');
  };

  const cardDescription = (card) => card.textContent.toLowerCase();
  // On phones the pills are one row that scrolls sideways (site-sections.css): keep the chosen
  // pill in view, and drop the fade at the right edge once the row is scrolled to its end.
  const pillRow = document.querySelector('[data-filters]');
  const markPillRowEnd = () => {
    if (!pillRow) return;
    pillRow.classList.toggle('is-scrolled-end', pillRow.scrollLeft + pillRow.clientWidth >= pillRow.scrollWidth - 4);
  };
  pillRow?.addEventListener('scroll', markPillRowEnd, { passive: true });
  window.addEventListener('resize', markPillRowEnd);
  markPillRowEnd();

  document.querySelectorAll('[data-filter]').forEach((button) => button.addEventListener('click', () => {
    active = button.dataset.filter === 'all' ? 'all' : button.textContent.trim();
    document.querySelectorAll('[data-filter]').forEach((pill) => pill.classList.toggle('active', pill === button));
    if (pillRow && pillRow.scrollWidth > pillRow.clientWidth) {
      const offset = button.getBoundingClientRect().left - pillRow.getBoundingClientRect().left;
      const left = pillRow.scrollLeft + offset - (pillRow.clientWidth - button.offsetWidth) / 2;
      pillRow.scrollTo({ left: Math.max(0, left), behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    }
    filter();
    if (search?.value.trim()) updateSuggestions();
  }));
  searchAllButton?.addEventListener('click', () => {
    active = 'all';
    document.querySelectorAll('[data-filter]').forEach((pill) => pill.classList.toggle('active', pill.dataset.filter === 'all'));
    filter();
    if (search?.value.trim()) updateSuggestions();
  });
  search?.addEventListener('input', () => {
    filter();
    updateSuggestions();
  });
  search?.addEventListener('keydown', (event) => {
    if (!suggestionItems.length) {
      if (event.key === 'Escape') closeSuggestions();
      return;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      const direction = event.key === 'ArrowDown' ? 1 : -1;
      suggestionIndex = (suggestionIndex + direction + suggestionItems.length) % suggestionItems.length;
      [...suggestions.children].forEach((button, index) => {
        button.setAttribute('aria-selected', index === suggestionIndex ? 'true' : 'false');
        button.classList.toggle('active', index === suggestionIndex);
      });
      const activeOption = suggestions.children[suggestionIndex];
      search.setAttribute('aria-activedescendant', activeOption.id);
      activeOption.scrollIntoView({ block: 'nearest' });
    } else if (event.key === 'Enter' && suggestionIndex >= 0) {
      event.preventDefault();
      chooseSuggestion(suggestionItems[suggestionIndex].card);
    } else if (event.key === 'Escape') {
      closeSuggestions();
    }
  });
  document.addEventListener('click', (event) => {
    if (!event.target.closest('.menu-search-wrap')) closeSuggestions();
  });
  const panel = document.querySelector('[data-customize-panel]');
  let selectedItem = null;
  let activeButton = null;
  let quantity = 1;
  const addButton = panel?.querySelector('[data-customize-add]');
  const quantityValue = panel?.querySelector('[data-customize-quantity-value]');
  const formatPrice = (value) => `₱${Number(value).toFixed(2)}`;
  const selectedExtras = () => [...panel.querySelectorAll('[data-customize-addon]:checked')].map((input) => ({
    id: Number(input.dataset.customizeAddon),
    name: input.dataset.addonName,
    price: Number(input.dataset.addonPrice),
  }));
  const updateCustomizeTotal = () => {
    if (!selectedItem || !addButton) return;
    const extrasTotal = selectedExtras().reduce((sum, extra) => sum + extra.price, 0);
    addButton.textContent = `Add to cart · ${formatPrice((Number(selectedItem.price) + extrasTotal) * quantity)}`;
  };
  const closePanel = () => {
    if (panel?.open) panel.close();
  };
  panel?.querySelector('[data-customize-close]')?.addEventListener('click', closePanel);
  panel?.addEventListener('click', (event) => {
    if (event.target === panel) closePanel();
  });
  panel?.addEventListener('cancel', (event) => {
    event.preventDefault();
    closePanel();
  });
  panel?.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    event.stopPropagation();
    closePanel();
  });
  panel?.addEventListener('close', () => {
    activeButton?.focus({ preventScroll: true });
  });
  panel?.querySelectorAll('[data-customize-addon]').forEach((input) => input.addEventListener('change', updateCustomizeTotal));
  panel?.querySelectorAll('[data-customize-quantity]').forEach((button) => button.addEventListener('click', () => {
    quantity = Math.min(50, Math.max(1, quantity + Number(button.dataset.customizeQuantity)));
    if (quantityValue) quantityValue.textContent = String(quantity);
    updateCustomizeTotal();
  }));
  document.querySelectorAll('[data-customize-item]').forEach((button) => button.addEventListener('click', () => {
    selectedItem = JSON.parse(button.dataset.customizeItem);
    activeButton = button;
    document.querySelector('[data-customize-title]').textContent = selectedItem.name;
    panel.querySelectorAll('[data-customize-addon]').forEach((input) => { input.checked = false; });
    panel.querySelector('[data-customize-extras]').hidden = !selectedItem.extras;
    panel.querySelector('[data-customize-spice]').hidden = !selectedItem.spice;
    panel.querySelector('#spice-level').value = 'regular';
    quantity = 1;
    if (quantityValue) quantityValue.textContent = '1';
    updateCustomizeTotal();
    panel.showModal();
    panel.querySelector('[data-customize-close]')?.focus();
  }));
  addButton?.addEventListener('click', () => {
    if (!selectedItem) return;
    const addons = selectedItem.extras ? selectedExtras() : [];
    const spice = selectedItem.spice ? panel.querySelector('#spice-level').value : 'regular';
    window.RiceMotoCart.add(selectedItem, quantity, addons, spice);
    closePanel();
    if(activeButton) { const old=activeButton.textContent; activeButton.textContent='Added ✓'; setTimeout(()=>activeButton.textContent=old,900); }
  });
  const areaForm = document.querySelector('[data-area-check]');
  const areaInput = document.querySelector('#area-address');
  const areaResult = document.querySelector('[data-area-result]');
  const areaName = document.querySelector('[data-area-name]');
  const areaFeedback = document.querySelector('[data-area-feedback]');
  const areaSubmitButton = document.querySelector('[data-area-submit]');
  const areaLocationButton = document.querySelector('[data-area-location]');
  let areaRequest = 0;

  const setAreaStatus = (title, message, state = 'loading') => {
    areaResult.classList.remove('hidden', 'is-error', 'is-success');
    if (state === 'error') areaResult.classList.add('is-error');
    if (state === 'success') areaResult.classList.add('is-success');
    areaName.textContent = title;
    areaFeedback.textContent = message;
  };

  const fetchJson = async (url) => {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 12000);
    try {
      const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'application/json' } });
      if (!response.ok) throw new Error('The map service is temporarily unavailable. Please try again.');
      return await response.json();
    } catch (error) {
      if (error.name === 'AbortError') throw new Error('The map service took too long to respond. Please try again.');
      throw error;
    } finally {
      clearTimeout(timeout);
    }
  };

  const resolvedNeighborhood = (address, displayName = '') => {
    const parts = [
      address?.barangay,
      address?.neighbourhood,
      address?.suburb,
      address?.quarter,
      address?.village,
      address?.town,
      address?.city_district,
      address?.city,
    ].filter((part, index, list) => part && list.indexOf(part) === index);
    return parts.slice(0, 2).join(', ') || displayName.split(',').slice(0, 2).join(', ').trim() || 'Selected area';
  };

  // Distance and fee come from our server, which uses the same routing services and fallbacks
  // as checkout, so this estimate matches the fee charged later.
  const checkRoute = async (latitude, longitude, neighborhood, requestId) => {
    setAreaStatus(neighborhood, 'Calculating approximate road distance and delivery fee…');
    const params = new URLSearchParams({ lat: String(latitude), lng: String(longitude) });
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    let response;
    let data;
    try {
      response = await fetch(`/api/delivery/estimate.php?${params}`, { signal: controller.signal, headers: { Accept: 'application/json' } });
      data = await response.json();
    } catch (error) {
      if (error.name === 'AbortError') throw new Error('The delivery check took too long. Please try again.');
      throw new Error('The delivery check is temporarily unavailable. Please try again.');
    } finally {
      clearTimeout(timeout);
    }
    if (requestId !== areaRequest) return;
    if (data?.outside) {
      setAreaStatus(neighborhood, String(data.error), 'error');
      return;
    }
    if (!response.ok || !Number.isFinite(Number(data?.distance_km))) {
      throw new Error(data?.error || 'The delivery check is temporarily unavailable. Please try again.');
    }
    const km = Number(data.distance_km);
    const kind = data.distance_estimated ? 'km (estimated)' : 'road km';
    setAreaStatus(neighborhood, `About ${km.toFixed(1)} ${kind} from the store · estimated delivery fee ₱${Number(data.delivery_fee).toFixed(2)}. Confirm your exact pin at checkout.`, 'success');
  };

  const reverseGeocode = async (latitude, longitude) => {
    const params = new URLSearchParams({
      format: 'jsonv2',
      lat: String(latitude),
      lon: String(longitude),
      addressdetails: '1',
    });
    const result = await fetchJson(`https://nominatim.openstreetmap.org/reverse?${params}`);
    const name = resolvedNeighborhood(result.address, result.display_name);
    if (!result.address && !result.display_name) throw new Error('No neighborhood was found for your location.');
    return name;
  };

  areaForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const neighborhood = areaInput.value.trim();
    if (!neighborhood) {
      setAreaStatus('Enter a neighborhood', 'Type a barangay or neighborhood to check delivery.', 'error');
      areaInput.focus();
      return;
    }

    const requestId = ++areaRequest;
    areaSubmitButton.disabled = true;
    areaLocationButton.disabled = true;
    areaSubmitButton.textContent = 'Checking…';
    areaLocationButton.textContent = 'Checking…';
    setAreaStatus('Finding your area', 'Searching OpenStreetMap near the store…');
    try {
      const storeContext = window.RiceMotoAreaCheck.address || 'Philippines';
      const params = new URLSearchParams({
        format: 'json',
        addressdetails: '1',
        countrycodes: 'ph',
        limit: '1',
        q: `${neighborhood}, ${storeContext}`,
      });
      const matches = await fetchJson(`https://nominatim.openstreetmap.org/search?${params}`);
      if (requestId !== areaRequest) return;
      if (!Array.isArray(matches) || !matches.length) {
        throw new Error('We could not find that neighborhood near the store. Try a barangay or nearby city.');
      }

      const latitude = Number(matches[0].lat);
      const longitude = Number(matches[0].lon);
      if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90 || !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
        throw new Error('The map search returned an invalid location. Try another neighborhood.');
      }
      const resolved = resolvedNeighborhood(matches[0].address, matches[0].display_name) || neighborhood;
      await checkRoute(latitude, longitude, resolved, requestId);
    } catch (error) {
      if (requestId === areaRequest) setAreaStatus('Unable to check delivery', error.message || 'Please try again.', 'error');
    } finally {
      if (requestId === areaRequest) {
        areaSubmitButton.disabled = false;
        areaLocationButton.disabled = false;
        areaSubmitButton.textContent = 'Check delivery';
        areaLocationButton.textContent = 'Use my location';
      }
    }
  });

  areaLocationButton?.addEventListener('click', async () => {
    const requestId = ++areaRequest;
    if (window.isSecureContext === false) {
      setAreaStatus('Location requires a secure connection', 'Open this page over HTTPS or localhost, or enter your neighborhood instead.', 'error');
      return;
    }
    if (!navigator.geolocation) {
      setAreaStatus('Location is unavailable', 'This browser does not support geolocation. Enter your neighborhood instead.', 'error');
      return;
    }

    areaLocationButton.disabled = true;
    areaSubmitButton.disabled = true;
    areaSubmitButton.textContent = 'Checking…';
    areaLocationButton.textContent = 'Finding location…';
    setAreaStatus('Finding your location', 'Allow location access to check your area and fee…');
    try {
      const position = await new Promise((resolve, reject) => {
        navigator.geolocation.getCurrentPosition(resolve, reject, {
          enableHighAccuracy: true,
          maximumAge: 60000,
          timeout: 15000,
        });
      });
      if (requestId !== areaRequest) return;
      const latitude = Number(position.coords.latitude);
      const longitude = Number(position.coords.longitude);
      if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90 || !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
        throw new Error('Your browser returned an invalid location. Try entering your neighborhood instead.');
      }

      setAreaStatus('Looking up your neighborhood', 'Resolving your location with OpenStreetMap…');
      const neighborhood = await reverseGeocode(latitude, longitude);
      if (requestId !== areaRequest) return;
      areaInput.value = neighborhood;
      await checkRoute(latitude, longitude, neighborhood, requestId);
    } catch (error) {
      if (requestId !== areaRequest) return;
      const messages = {
        1: 'Location permission was denied. Allow access or enter your neighborhood instead.',
        2: 'Your location is unavailable right now. Try again or enter your neighborhood.',
        3: 'Finding your location timed out. Try again or enter your neighborhood.',
      };
      setAreaStatus('Unable to check your location', messages[error.code] || error.message || 'Please enter your neighborhood instead.', 'error');
    } finally {
      if (requestId === areaRequest) {
        areaLocationButton.disabled = false;
        areaSubmitButton.disabled = false;
        areaSubmitButton.textContent = 'Check delivery';
        areaLocationButton.textContent = 'Use my location';
      }
    }
  });
})();
