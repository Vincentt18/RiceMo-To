(() => {
  const toastStack = document.querySelector('[data-rider-toasts]');
  window.showRiderToast = (message, type = 'success') => {
    if (!toastStack) return;
    const toast = document.createElement('div');
    toast.className = `rider-toast is-${type}`;
    toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    toastStack.appendChild(toast);
    window.setTimeout(() => toast.remove(), 5000);
  };

  // Online / On break / Offline. The server owns the state; this keeps the header
  // in sync and runs the break countdown (the server ends the break on its own too).
  const availabilityRoot = document.querySelector('[data-rider-availability-root]');
  const availability = document.querySelector('[data-rider-availability]');
  const availabilityLabel = document.querySelector('[data-rider-availability-label]');
  const availabilityNote = document.querySelector('[data-rider-availability-note]');
  const breakToggle = document.querySelector('[data-rider-break-toggle]');
  const breakLabel = document.querySelector('[data-rider-break-label]');
  const breakDialog = document.querySelector('[data-rider-break-dialog]');
  if (availabilityRoot && availability && availabilityLabel) {
    let state = availabilityRoot.dataset.state || 'online';
    let breakEndsAt = state === 'break' ? Date.now() + (Number(availabilityRoot.dataset.breakSeconds) || 0) * 1000 : 0;
    let saving = false;
    let ticker = null;
    try { window.localStorage.removeItem('riceMotoRiderAvailability'); } catch { /* old device-only setting */ }

    const clock = (seconds) => `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
    const timeOfDay = (ms) => new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit' }).format(new Date(ms));
    const secondsLeft = () => Math.max(0, Math.ceil((breakEndsAt - Date.now()) / 1000));

    const render = () => {
      availabilityRoot.dataset.state = state;
      availability.setAttribute('aria-checked', String(state === 'online'));
      if (state === 'break') {
        availabilityLabel.textContent = `On break · ${clock(secondsLeft())}`;
        if (availabilityNote) availabilityNote.textContent = `Back at ${timeOfDay(breakEndsAt)}`;
      } else {
        availabilityLabel.textContent = state === 'online' ? 'Online' : 'Offline';
        if (availabilityNote) availabilityNote.textContent = state === 'online' ? 'Taking orders' : 'Not taking orders';
      }
      if (breakToggle) breakToggle.hidden = state === 'offline';
      if (breakLabel) breakLabel.textContent = state === 'break' ? 'End break' : 'Break';
      breakToggle?.setAttribute('aria-label', state === 'break' ? 'End break now' : 'Take a break');
    };

    const apply = (data) => {
      state = ['online', 'offline', 'break'].includes(data.state) ? data.state : 'online';
      breakEndsAt = state === 'break' ? Date.now() + (Number(data.break_seconds_left) || 0) * 1000 : 0;
      startTicker();
      render();
    };

    // Ask the server for the real state (after the timer runs out, or when the
    // phone wakes up and the countdown may have drifted).
    const sync = async () => {
      try {
        const response = await fetch('/api/deliveries/availability.php', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
        const data = await response.json();
        if (response.ok && data.ok) apply(data);
      } catch { /* keep the local view; the next sync will correct it */ }
    };

    function startTicker() {
      window.clearInterval(ticker);
      ticker = null;
      if (state !== 'break') return;
      ticker = window.setInterval(() => {
        if (secondsLeft() > 0) { render(); return; }
        state = 'online';
        breakEndsAt = 0;
        startTicker();
        render();
        window.showRiderToast('Break over. You’re Online again and can get new deliveries.', 'success');
        sync();
      }, 1000);
    }

    const save = async (payload) => {
      if (saving) return;
      saving = true;
      availabilityRoot.setAttribute('aria-busy', 'true');
      try {
        const response = await fetch('/api/deliveries/availability.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': availabilityRoot.dataset.csrf || '' },
          body: JSON.stringify(payload),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.ok) throw new Error(data.error || 'Availability could not be saved. Please try again.');
        apply(data);
        const active = Number(data.active_deliveries) || 0;
        const finish = active ? ` Please finish your ${active} active ${active === 1 ? 'delivery' : 'deliveries'}.` : '';
        const message = {
          online: 'You’re Online. The kitchen can assign you new deliveries.',
          offline: `You’re Offline. You won’t get new deliveries.${finish}`,
          break: `Enjoy your break. You’ll be Online again at ${timeOfDay(breakEndsAt)}.${finish}`,
        }[state];
        window.showRiderToast(message, 'success');
      } catch (error) {
        render();
        window.showRiderToast(error.message, 'error');
      } finally {
        saving = false;
        availabilityRoot.removeAttribute('aria-busy');
      }
    };

    // The switch: Online <-> Offline. While on a break it ends the break.
    availability.addEventListener('click', () => save({ state: state === 'online' ? 'offline' : 'online' }));

    breakToggle?.addEventListener('click', () => {
      if (state === 'break') { save({ state: 'online' }); return; }
      if (breakDialog instanceof HTMLDialogElement) breakDialog.showModal();
    });
    breakDialog?.addEventListener('click', (event) => {
      const target = event.target instanceof Element ? event.target : null;
      if (target === breakDialog || target?.closest('[data-rider-break-cancel]')) { breakDialog.close(); return; }
      const option = target?.closest('[data-break-minutes]');
      if (!option) return;
      breakDialog.close();
      save({ state: 'break', minutes: Number(option.dataset.breakMinutes) });
    });

    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') sync(); });
    // Timing in makes a rider Online; timing out makes them Offline (shift-clock.js).
    window.addEventListener('ricemoto:availability-changed', sync);
    startTicker();
    render();
  }

  const views = [...document.querySelectorAll('[data-rider-view]')];
  const tabs = [...document.querySelectorAll('.rider-tabbar a')];
  if (!views.length) return;

  const showViewFromHash = () => {
    const view = window.location.hash === '#history' ? 'history' : 'deliveries';
    views.forEach((section) => {
      section.hidden = section.dataset.riderView !== view;
    });
    tabs.forEach((tab) => {
      const active = view === 'history'
        ? tab.hash === '#history'
        : tab.pathname.endsWith('/rider/deliveries.php') && !tab.hash;
      if (active) tab.setAttribute('aria-current', 'page');
      else tab.removeAttribute('aria-current');
    });
  };

  window.addEventListener('hashchange', () => {
    showViewFromHash();
    // Maps measured while their tab was hidden need resizing.
    window.RiceMotoRouteMap?.refresh();
  });
  showViewFromHash();
})();
