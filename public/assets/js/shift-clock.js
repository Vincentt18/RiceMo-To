// Time in / Time out bar for staff and riders. The server records the times (its clock,
// not the phone's); this keeps the running totals up to date and saves the taps.
(() => {
  const bar = document.querySelector('[data-shift-bar]');
  if (!bar) return;
  const title = bar.querySelector('[data-shift-title]');
  const detail = bar.querySelector('[data-shift-detail]');
  const button = bar.querySelector('[data-shift-toggle]');
  if (!title || !detail || !button) return;

  const longSeconds = (Number(bar.dataset.longHours) || 14) * 3600;
  let state = {
    onShift: bar.dataset.onShift === '1',
    since: bar.dataset.since || '',
    seconds: Number(bar.dataset.seconds) || 0,
    today: Number(bar.dataset.todaySeconds) || 0,
  };
  let loadedAt = Date.now();
  let saving = false;

  const toast = (message, type = 'success') => {
    if (typeof window.showAdminToast === 'function') window.showAdminToast(message, type);
    else if (typeof window.showRiderToast === 'function') window.showRiderToast(message, type);
  };
  const duration = (seconds) => {
    const minutes = Math.floor(Math.max(0, seconds) / 60);
    return minutes < 60 ? `${minutes}m` : `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}m`;
  };
  const manilaDate = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
  // "2026-12-06 08:05:00" (store time) → "8:05 AM", or "Dec 5, 8:05 PM" when it wasn't today.
  const sinceLabel = (since) => {
    const match = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(since);
    if (!match) return '';
    const hour = Number(match[4]);
    const time = `${hour % 12 || 12}:${match[5]} ${hour < 12 ? 'AM' : 'PM'}`;
    if (`${match[1]}-${match[2]}-${match[3]}` === manilaDate()) return time;
    const month = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][Number(match[2]) - 1];
    return `${month} ${Number(match[3])}, ${time}`;
  };

  const render = () => {
    const elapsed = state.onShift ? Math.floor((Date.now() - loadedAt) / 1000) : 0;
    const current = state.seconds + elapsed;
    const today = state.today + elapsed;
    const isLong = state.onShift && current > longSeconds;
    bar.classList.toggle('is-on', state.onShift);
    bar.classList.toggle('is-long', isLong);
    bar.dataset.onShift = state.onShift ? '1' : '0';
    button.textContent = state.onShift ? 'Time out' : 'Time in';
    button.setAttribute('aria-label', state.onShift ? 'Time out: end your shift' : 'Time in: start your shift');
    if (state.onShift) {
      title.textContent = `On shift since ${sinceLabel(state.since)}`;
      detail.textContent = isLong
        ? `${duration(current)} so far. Did you forget to time out?`
        : `${duration(current)} so far · today ${duration(today)}`;
    } else {
      title.textContent = 'You’re not timed in';
      detail.textContent = state.today > 0 ? `Worked today: ${duration(state.today)}` : 'Tap Time in when you start work.';
    }
  };

  const apply = (data) => {
    if (typeof data.on_shift !== 'boolean') return;
    state = { onShift: data.on_shift, since: data.since || '', seconds: Number(data.seconds) || 0, today: Number(data.today_seconds) || 0 };
    loadedAt = Date.now();
    render();
  };

  const sync = async () => {
    try {
      const response = await fetch('/api/staff/shift.php', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
      const data = await response.json();
      if (response.ok && data.ok) apply(data);
    } catch { /* keep the local view; the next sync corrects it */ }
  };

  button.addEventListener('click', async () => {
    if (saving) return;
    const action = state.onShift ? 'out' : 'in';
    if (action === 'out') {
      const worked = duration(state.seconds + Math.floor((Date.now() - loadedAt) / 1000));
      const riderNote = bar.dataset.role === 'rider' ? ' You’ll be Offline and won’t get new deliveries.' : '';
      if (!window.confirm(`Time out now? This shift: ${worked}.${riderNote}`)) return;
    }
    saving = true;
    button.disabled = true;
    bar.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch('/api/staff/shift.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': bar.dataset.csrf || '' },
        body: JSON.stringify({ action }),
      });
      const data = await response.json().catch(() => ({}));
      apply(data); // also on "already timed in", so the bar shows the real state
      if (!response.ok || !data.ok) throw new Error(data.error || 'Your time could not be saved. Please try again.');
      if (action === 'in') {
        toast(bar.dataset.role === 'rider' ? `Timed in at ${sinceLabel(state.since)}. You’re Online for deliveries.` : `Timed in at ${sinceLabel(state.since)}. Have a good shift!`);
      } else {
        toast(`Timed out. Today: ${duration(state.today)}.`);
      }
      // The rider header's Online/Offline switch changes with the shift.
      window.dispatchEvent(new CustomEvent('ricemoto:availability-changed'));
    } catch (error) {
      toast(error.message, 'error');
    } finally {
      saving = false;
      button.disabled = false;
      bar.removeAttribute('aria-busy');
    }
  });

  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') sync(); });
  window.setInterval(render, 20000);
  render();
})();
