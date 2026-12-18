(() => {
  const toastStack = document.querySelector('[data-admin-toast-stack]');
  window.showAdminToast = (message, type = 'success') => {
    if (!toastStack) return;
    const toast = document.createElement('div');
    toast.className = `admin-toast is-${type}`;
    toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    toastStack.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4500);
  };

  const frame = document.querySelector('.admin-frame');
  const toggle = document.querySelector('[data-admin-menu-toggle]');
  const close = document.querySelector('[data-admin-menu-close]');
  if (!frame || !toggle || !close) return;

  const setOpen = (open) => {
    frame.classList.toggle('is-sidebar-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Close workspace navigation' : 'Open workspace navigation');
  };

  toggle.addEventListener('click', () => setOpen(!frame.classList.contains('is-sidebar-open')));
  close.addEventListener('click', () => setOpen(false));
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') setOpen(false);
  });
  document.addEventListener('click', (event) => {
    document.querySelectorAll('.admin-profile-menu[open], .admin-notifications[open]').forEach((menu) => {
      if (!menu.contains(event.target)) menu.open = false;
    });
  });
})();

// Top-bar bell: live alerts, refreshed every 30 seconds (also in a background tab, so the
// chime and browser pop-ups can tell the admin about new alerts while they work elsewhere).
(() => {
  const root = document.querySelector('[data-admin-notifications]');
  if (!root) return;
  const summary = root.querySelector('[data-notification-summary]');
  const badge = root.querySelector('[data-notification-badge]');
  const list = root.querySelector('[data-notification-list]');
  const empty = root.querySelector('[data-notification-empty]');
  const updated = root.querySelector('[data-notification-updated]');
  const soundButton = root.querySelector('[data-notification-sound]');
  const popupButton = root.querySelector('[data-notification-popups]');
  const levels = ['urgent', 'attention', 'info'];
  // The kitchen board already beeps for new orders; the bell does not repeat that one.
  const kitchenBoard = Boolean(document.querySelector('[data-kitchen-mute]'));
  const SOUND_KEY = 'riceMotoAdminAlertSound';
  let timer = null;
  let loading = false;
  // Set once the server says the session ended: further checks would only get 401 again.
  let signedOut = false;
  let previousCounts = null;
  let audioContext = null;

  const readSoundOn = () => {
    try { return window.localStorage.getItem(SOUND_KEY) !== 'off'; } catch { return true; }
  };
  let soundOn = readSoundOn();

  const countsOf = (alerts) => Object.fromEntries(alerts.map((alert) => [String(alert.key), Number(alert.count) || 0]));

  // Short two-note chime (Web Audio, no sound file needed).
  const chime = () => {
    if (!soundOn) return;
    try {
      audioContext ||= new (window.AudioContext || window.webkitAudioContext)();
      if (audioContext.state === 'suspended') audioContext.resume();
      [[660, 0], [880, 0.16]].forEach(([frequency, delay]) => {
        const start = audioContext.currentTime + delay;
        const oscillator = audioContext.createOscillator();
        const gain = audioContext.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.value = frequency;
        gain.gain.setValueAtTime(0.0001, start);
        gain.gain.exponentialRampToValueAtTime(0.14, start + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.35);
        oscillator.connect(gain);
        gain.connect(audioContext.destination);
        oscillator.start(start);
        oscillator.stop(start + 0.36);
      });
    } catch (error) {
      console.warn('Alert sound is unavailable.', error);
    }
  };
  // Browsers only allow audio after the user has interacted with the page once.
  const unlockAudio = () => {
    try {
      audioContext ||= new (window.AudioContext || window.webkitAudioContext)();
      if (audioContext.state === 'suspended') audioContext.resume();
    } catch { /* audio unsupported */ }
  };
  document.addEventListener('pointerdown', unlockAudio, { once: true });
  document.addEventListener('keydown', unlockAudio, { once: true });

  const popupsSupported = 'Notification' in window && window.isSecureContext;
  const showPopup = (alerts) => {
    if (!popupsSupported || Notification.permission !== 'granted' || !document.hidden) return;
    const [first, ...rest] = alerts;
    try {
      const popup = new Notification(`Rice Mo’To · ${first.title}`, {
        body: rest.length ? `Also: ${rest.map((alert) => alert.title).join(' · ')}` : String(first.detail || ''),
        icon: '/assets/images/rice-moto-seal.png',
        tag: 'rice-moto-admin-alerts',
      });
      popup.onclick = () => {
        window.focus();
        if (first.href) window.location.href = String(first.href);
        popup.close();
      };
    } catch (error) {
      console.warn('Browser pop-up could not be shown.', error);
    }
  };

  const renderControls = () => {
    if (soundButton) {
      soundButton.setAttribute('aria-pressed', String(soundOn));
      soundButton.textContent = soundOn ? 'Sound on' : 'Sound off';
    }
    if (popupButton) {
      if (!popupsSupported || Notification.permission === 'denied') {
        popupButton.hidden = false;
        popupButton.disabled = true;
        popupButton.textContent = popupsSupported ? 'Pop-ups blocked in browser settings' : 'Pop-ups need HTTPS';
      } else if (Notification.permission === 'granted') {
        popupButton.hidden = false;
        popupButton.disabled = true;
        popupButton.textContent = 'Pop-ups on';
      } else {
        popupButton.hidden = false;
        popupButton.disabled = false;
        popupButton.textContent = 'Turn on pop-ups';
      }
    }
  };

  soundButton?.addEventListener('click', () => {
    soundOn = !soundOn;
    try { window.localStorage.setItem(SOUND_KEY, soundOn ? 'on' : 'off'); } catch { /* private mode */ }
    renderControls();
    if (soundOn) chime();
  });
  popupButton?.addEventListener('click', async () => {
    if (!popupsSupported) return;
    try {
      await Notification.requestPermission();
    } catch (error) {
      console.warn('Pop-up permission request failed.', error);
    }
    renderControls();
  });

  const render = (data) => {
    const alerts = Array.isArray(data.alerts) ? data.alerts : [];
    const count = Number(data.badge) || 0;
    badge.textContent = count > 99 ? '99+' : String(count);
    badge.hidden = count <= 0;
    summary.setAttribute('aria-label', count > 0 ? `Notifications, ${count} need attention` : 'Notifications');
    list.replaceChildren(...alerts.map((alert) => {
      const item = document.createElement('li');
      const link = document.createElement('a');
      const level = levels.includes(alert.level) ? alert.level : 'info';
      link.className = `admin-notification-item is-${level}`;
      link.href = String(alert.href || '/staff/kitchen-board.php');
      const dot = document.createElement('span');
      dot.className = 'admin-notification-dot';
      dot.setAttribute('aria-hidden', 'true');
      const text = document.createElement('span');
      const title = document.createElement('b');
      title.textContent = String(alert.title || '');
      const detail = document.createElement('small');
      detail.textContent = String(alert.detail || '');
      text.append(title, detail);
      link.append(dot, text);
      item.append(link);
      return item;
    }));
    list.hidden = alerts.length === 0;
    empty.hidden = alerts.length > 0;
    updated.textContent = `Updated ${new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;

    // Alert only for things that need action and grew since the last check.
    const counts = countsOf(alerts);
    if (previousCounts) {
      const grown = alerts.filter((alert) => alert.level !== 'info'
        && (Number(alert.count) || 0) > (previousCounts[String(alert.key)] || 0));
      const audible = grown.filter((alert) => !(kitchenBoard && alert.key === 'new_orders'));
      if (audible.length) chime();
      if (grown.length) showPopup(grown);
    }
    previousCounts = counts;
  };

  const refresh = async () => {
    if (loading || signedOut) return;
    loading = true;
    try {
      const response = await fetch('/api/admin/notifications.php', { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
      if (response.status === 401) {
        signedOut = true;
        window.clearInterval(timer);
        updated.textContent = 'Signed out. Reload to sign in again.';
        return;
      }
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      render(await response.json());
    } catch (error) {
      updated.textContent = 'Couldn’t refresh. Retrying…';
    } finally {
      loading = false;
    }
  };

  // Start from what the page already shows, so loading a page never chimes.
  previousCounts = Object.fromEntries([...list.querySelectorAll('[data-alert-key]')]
    .map((item) => [item.dataset.alertKey, Number(item.dataset.alertCount) || 0]));
  renderControls();
  timer = window.setInterval(refresh, 30000);
  root.addEventListener('toggle', () => { if (root.open) refresh(); });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && root.open) {
      root.open = false;
      summary.focus();
    }
  });
})();
