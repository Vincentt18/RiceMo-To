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

// Charts (Chart.js), from window.RiceMotoReportCharts (admin/reports.php). Each chart sits above
// its table, which keeps the exact numbers for printing and screen readers.
(() => {
  const data = window.RiceMotoReportCharts;
  const boot = () => {
    if (!data || !window.Chart) return;
    const Chart = window.Chart;
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    Chart.defaults.font.family = "Inter, system-ui, sans-serif";
    Chart.defaults.color = '#52525b';
    if (reduceMotion) Chart.defaults.animation = false;

    const AMBER = '#f59e0b';
    const INK = '#18181b';
    // The same colour means the same kind of thing in every chart.
    const PALETTE = ['#f59e0b', '#2563eb', '#16a34a', '#9333ea', '#0891b2', '#dc2626', '#a16207', '#64748b'];
    const peso = (value) => `₱${Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
    const pesoShort = (value) => `₱${Number(value).toLocaleString(undefined, { maximumFractionDigits: 0 })}`;
    const charts = [];
    const canvas = (name) => document.querySelector(`[data-report-chart="${name}"]`);
    const grid = { color: '#f4f4f5' };
    const base = { responsive: true, maintainAspectRatio: false };

    // Total in the middle of a donut.
    const centerTotal = {
      id: 'centerTotal',
      afterDraw(chart, _args, options) {
        if (!options?.text) return;
        const { ctx, chartArea } = chart;
        const x = (chartArea.left + chartArea.right) / 2;
        const y = (chartArea.top + chartArea.bottom) / 2;
        ctx.save();
        ctx.textAlign = 'center';
        ctx.fillStyle = INK;
        ctx.font = "800 15px 'Plus Jakarta Sans', Inter, sans-serif";
        ctx.fillText(options.text, x, y);
        ctx.fillStyle = '#71717a';
        ctx.font = '600 11px Inter, sans-serif';
        ctx.fillText(options.caption || '', x, y + 16);
        ctx.restore();
      },
    };

    // Sales trend: net sales as bars, paid orders as a line on its own axis.
    const trend = data.trend || { labels: [] };
    if (canvas('trend') && trend.labels.length) {
      charts.push(new Chart(canvas('trend'), {
        data: {
          labels: trend.labels,
          datasets: [
            { type: 'bar', label: 'Net sales', data: trend.net, backgroundColor: 'rgba(245,158,11,.75)', borderRadius: 4, yAxisID: 'y', order: 2 },
            { type: 'line', label: 'Paid orders', data: trend.orders, borderColor: INK, backgroundColor: INK, pointRadius: trend.labels.length > 31 ? 0 : 3, tension: 0.3, yAxisID: 'orders', order: 1 },
          ],
        },
        options: {
          ...base,
          interaction: { mode: 'index', intersect: false },
          plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: (c) => c.dataset.yAxisID === 'y' ? ` Net sales ${peso(c.raw)}` : ` ${c.raw} paid orders` } } },
          scales: {
            y: { beginAtZero: true, grid, ticks: { callback: pesoShort } },
            orders: { beginAtZero: true, position: 'right', grid: { display: false }, ticks: { precision: 0 } },
            x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10 } },
          },
        },
      }));
    }

    // Average order value: net sales ÷ paid orders (a gap where there were none).
    if (canvas('average') && trend.labels.length) {
      const average = trend.net.map((net, index) => (trend.orders[index] > 0 ? Math.round((net / trend.orders[index]) * 100) / 100 : null));
      charts.push(new Chart(canvas('average'), {
        type: 'line',
        data: { labels: trend.labels, datasets: [{ label: 'Average order', data: average, borderColor: '#d97706', backgroundColor: 'rgba(245,158,11,.12)', fill: true, spanGaps: true, tension: 0.3, pointRadius: trend.labels.length > 31 ? 0 : 2 }] },
        options: {
          ...base,
          plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => ` Average order ${peso(c.raw)}` } } },
          scales: { y: { grid, ticks: { callback: pesoShort } }, x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } } },
        },
      }));
    }

    // Best sellers: horizontal bars, best at the top.
    const items = data.items || [];
    if (canvas('items') && items.length) {
      charts.push(new Chart(canvas('items'), {
        type: 'bar',
        data: { labels: items.map((item) => item.label), datasets: [{ label: 'Sold', data: items.map((item) => item.quantity), backgroundColor: items.map((_item, index) => (index === 0 ? AMBER : 'rgba(245,158,11,.55)')), borderRadius: 4 }] },
        options: {
          ...base,
          indexAxis: 'y',
          plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => ` ${c.raw} sold · ${peso(items[c.dataIndex].revenue)}` } } },
          scales: { x: { beginAtZero: true, grid, ticks: { precision: 0 } }, y: { grid: { display: false } } },
        },
      }));
    }

    // Parts of the whole: a donut for a few parts, bars when there are more than five.
    const parts = (name, rows, caption) => {
      const element = canvas(name);
      const shown = (rows || []).filter((row) => row.net > 0);
      if (!element || !shown.length) return;
      const total = shown.reduce((sum, row) => sum + row.net, 0);
      const share = (value) => `${Math.round((value / total) * 100)}%`;
      if (shown.length > 5) {
        element.parentElement.classList.replace('is-donut', 'is-bars');
        element.parentElement.style.setProperty('--bars', String(shown.length));
        charts.push(new Chart(element, {
          type: 'bar',
          data: { labels: shown.map((row) => row.label), datasets: [{ data: shown.map((row) => row.net), backgroundColor: shown.map((_row, index) => PALETTE[index % PALETTE.length]), borderRadius: 4 }] },
          options: { ...base, indexAxis: 'y', plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => ` ${peso(c.raw)} · ${share(c.raw)}` } } }, scales: { x: { beginAtZero: true, grid, ticks: { callback: pesoShort } }, y: { grid: { display: false } } } },
        }));
        return;
      }
      charts.push(new Chart(element, {
        type: 'doughnut',
        data: { labels: shown.map((row) => row.label), datasets: [{ data: shown.map((row) => row.net), backgroundColor: shown.map((_row, index) => PALETTE[index % PALETTE.length]), borderColor: '#fff', borderWidth: 2 }] },
        options: {
          ...base,
          cutout: '64%',
          plugins: {
            legend: { position: 'bottom', labels: { boxWidth: 12, generateLabels: (chart) => Chart.overrides.doughnut.plugins.legend.labels.generateLabels(chart).map((label) => ({ ...label, text: `${label.text} · ${share(shown[label.index].net)}` })) } },
            tooltip: { callbacks: { label: (c) => ` ${c.label}: ${peso(c.raw)} (${share(c.raw)})` } },
            centerTotal: { text: pesoShort(total), caption },
          },
        },
        plugins: [centerTotal],
      }));
    };
    parts('categories', data.categories, 'revenue');
    parts('type', data.type, 'net sales');
    parts('payment', data.payment, 'net sales');

    // Printing: show the figures tables that are folded away, and redraw the charts at paper size.
    const folded = [...document.querySelectorAll('[data-report-figures]')];
    let reopen = [];
    window.addEventListener('beforeprint', () => {
      reopen = folded.filter((details) => !details.open);
      reopen.forEach((details) => { details.open = true; });
      charts.forEach((chart) => chart.resize());
    });
    window.addEventListener('afterprint', () => {
      reopen.forEach((details) => { details.open = false; });
      charts.forEach((chart) => chart.resize());
    });
  };
  // Chart.js loads with "defer" too; wait for it.
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
