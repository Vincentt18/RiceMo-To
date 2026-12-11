(() => {
  const button = document.querySelector('[data-store-use-location]');
  const status = document.querySelector('[data-store-location-status]');
  const address = document.querySelector('#store-address');
  const latitude = document.querySelector('#kitchen-latitude');
  const longitude = document.querySelector('#kitchen-longitude');

  if (!button || !status || !address || !latitude || !longitude) return;

  button.addEventListener('click', async () => {
    if (window.isSecureContext === false) {
      status.textContent = 'Location access requires HTTPS or localhost. Enter the address and coordinates manually.';
      return;
    }
    if (!navigator.geolocation) {
      status.textContent = 'Location is not supported by this browser. Enter the address and coordinates manually.';
      return;
    }

    button.disabled = true;
    button.textContent = 'Finding location…';
    status.textContent = 'Requesting your current location…';
    const addressBeforeLookup = address.value;

    try {
      const position = await new Promise((resolve, reject) => {
        navigator.geolocation.getCurrentPosition(resolve, reject, {
          enableHighAccuracy: true,
          maximumAge: 60000,
          timeout: 15000,
        });
      });
      const lat = Number(position.coords.latitude);
      const lng = Number(position.coords.longitude);
      if (!Number.isFinite(lat) || lat < -90 || lat > 90 || !Number.isFinite(lng) || lng < -180 || lng > 180) {
        throw new Error('The browser returned invalid coordinates.');
      }

      latitude.value = lat.toFixed(7);
      longitude.value = lng.toFixed(7);
      status.textContent = 'Coordinates set. Looking up the street address…';

      try {
        const response = await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&zoom=18&addressdetails=1`, {
          headers: { Accept: 'application/json' },
        });
        if (!response.ok) throw new Error('Address lookup failed.');
        const result = await response.json();
        if (typeof result.display_name !== 'string' || !result.display_name.trim()) {
          throw new Error('No street address was found for this location.');
        }
        if (address.value === addressBeforeLookup) {
          address.value = result.display_name;
          status.textContent = 'Location added. Review the address and coordinates, then save the settings.';
        } else {
          status.textContent = 'Coordinates added. Your edited address was kept; review the settings before saving.';
        }
      } catch {
        status.textContent = 'Coordinates added, but the street address could not be found. Enter it manually before saving.';
      }
    } catch (error) {
      const messages = {
        1: 'Location permission was denied. Allow access or enter the store location manually.',
        2: 'Your location is unavailable right now. Try again or enter it manually.',
        3: 'Finding your location timed out. Try again or enter it manually.',
      };
      status.textContent = messages[error.code] || 'Unable to get your location. Enter the store location manually.';
    } finally {
      button.disabled = false;
      button.textContent = 'Use my current location';
    }
  });
})();

(() => {
  const openInput = document.querySelector('#open-time');
  const closeInput = document.querySelector('#close-time');
  const preview = document.querySelector('[data-business-hours-preview]');
  const currentTime = document.querySelector('[data-current-time]');

  const formatTime = (value) => {
    if (!value) return '';
    const [h, m] = value.split(':').map(Number);
    if (!Number.isFinite(h) || !Number.isFinite(m)) return '';
    const date = new Date();
    date.setHours(h, m, 0, 0);
    return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  };

  const updatePreview = () => {
    if (!preview) return;
    const open = formatTime(openInput?.value || '');
    const close = formatTime(closeInput?.value || '');
    preview.textContent = open && close ? `Daily · ${open} – ${close}` : 'Set opening and closing times';
  };

  const updateClock = () => {
    if (currentTime) {
      currentTime.textContent = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
    }
  };

  openInput?.addEventListener('input', updatePreview);
  closeInput?.addEventListener('input', updatePreview);
  openInput?.addEventListener('change', updatePreview);
  closeInput?.addEventListener('change', updatePreview);
  updatePreview();
  updateClock();
  setInterval(updateClock, 1000);
})();

(() => {
  const tabs = [...document.querySelectorAll('[data-settings-tab]')];
  const panels = [...document.querySelectorAll('[data-settings-panel]')];
  const activateTab = (tab, moveFocus = false) => {
    tabs.forEach((candidate) => {
      const active = candidate === tab;
      candidate.setAttribute('aria-selected', String(active));
      candidate.tabIndex = active ? 0 : -1;
    });
    panels.forEach((panel) => {
      panel.hidden = panel.dataset.settingsPanel !== tab.dataset.settingsTab;
    });
    if (moveFocus) tab.focus();
  };

  tabs.forEach((tab, index) => {
    tab.addEventListener('click', () => activateTab(tab));
    tab.addEventListener('keydown', (event) => {
      const direction = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
      const targetIndex = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + direction + tabs.length) % tabs.length;
      if (!direction && event.key !== 'Home' && event.key !== 'End') return;
      event.preventDefault();
      activateTab(tabs[targetIndex], true);
    });
  });

  const userFilter = document.querySelector('[data-audit-user]');
  const actionFilter = document.querySelector('[data-audit-action]');
  const dateFilter = document.querySelector('[data-audit-date]');
  const auditRows = [...document.querySelectorAll('[data-audit-row]')];
  const auditEmpty = document.querySelector('[data-audit-empty]');
  const filterAudit = () => {
    const user = userFilter?.value || 'all';
    const action = actionFilter?.value || 'all';
    const date = dateFilter?.value || '';
    let visible = 0;
    auditRows.forEach((row) => {
      const matches = (user === 'all' || row.dataset.user === user)
        && (action === 'all' || row.dataset.action === action)
        && (!date || row.dataset.date === date);
      row.hidden = !matches;
      if (matches) visible += 1;
    });
    if (auditEmpty) auditEmpty.hidden = visible > 0;
  };

  userFilter?.addEventListener('change', filterAudit);
  actionFilter?.addEventListener('change', filterAudit);
  dateFilter?.addEventListener('change', filterAudit);
})();
