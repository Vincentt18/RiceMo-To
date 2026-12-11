// Small delivery route maps (kitchen → customer) for cards that are re-rendered with innerHTML.
// Pages put RiceMotoRouteMap.placeholder(key) in their card markup, then call mount() after
// every render. Live maps are cached by key and moved back into place, so a refresh does not
// rebuild them or reset the rider's zoom.
(() => {
  const cache = new Map();

  const validPoint = (point) => Array.isArray(point)
    && Number.isFinite(Number(point[0])) && Number.isFinite(Number(point[1]))
    && Math.abs(Number(point[0])) <= 90 && Math.abs(Number(point[1])) <= 180;

  /** Returns { points, estimated } or null when there is nothing to draw. */
  const routePoints = (store, destination, route) => {
    if (!validPoint(store) || !validPoint(destination)) return null;
    const path = Array.isArray(route?.path) ? route.path.filter(validPoint).map((p) => [Number(p[0]), Number(p[1])]) : [];
    if (path.length >= 2) return { points: path, estimated: false };
    return { points: [store.map(Number), destination.map(Number)], estimated: true };
  };

  const icon = (className, label) => window.L.divIcon({
    className: `route-map-pin ${className}`,
    html: `<span aria-hidden="true">${label}</span>`,
    iconSize: [30, 30],
    iconAnchor: [15, 15],
  });

  const build = (key, store, destination, drawn) => {
    const element = document.createElement('div');
    element.className = 'route-map';
    element.dataset.routeMapKey = key;
    element.setAttribute('role', 'img');
    element.setAttribute('aria-label', drawn.estimated
      ? 'Map with a straight line from the kitchen to the delivery address'
      : 'Map of the road route from the kitchen to the delivery address');
    const touch = window.matchMedia('(pointer: coarse)').matches;
    const map = window.L.map(element, {
      scrollWheelZoom: false,
      dragging: !touch,
      touchZoom: true,
      tap: false,
      attributionControl: true,
      zoomControl: true,
    });
    const tiles = window.RiceMotoMapTiles || {};
    window.L.tileLayer(tiles.url || 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: Number(tiles.maxZoom) || 19,
      attribution: tiles.attribution || '&copy; OpenStreetMap contributors',
    }).addTo(map);
    window.L.polyline(drawn.points, {
      color: '#d97706',
      weight: 5,
      opacity: 0.9,
      dashArray: drawn.estimated ? '8 10' : null,
      lineCap: 'round',
      lineJoin: 'round',
      interactive: false,
    }).addTo(map);
    window.L.marker(store, { icon: icon('is-store', 'R'), keyboard: false, title: 'Rice Mo’To kitchen' }).addTo(map);
    window.L.marker(destination, { icon: icon('is-destination', '⌂'), keyboard: false, title: 'Delivery address' }).addTo(map);
    const bounds = window.L.latLngBounds([...drawn.points, store, destination]);
    return { element, map, bounds, fitted: false };
  };

  const fit = (entry) => {
    entry.map.invalidateSize({ pan: false });
    if (!entry.fitted && entry.element.offsetWidth > 0 && entry.element.offsetHeight > 0) {
      entry.map.fitBounds(entry.bounds, { padding: [28, 28], maxZoom: 17, animate: false });
      entry.fitted = true;
    }
  };

  window.RiceMotoRouteMap = {
    available: () => Boolean(window.L),

    placeholder: (key) => `<div class="route-map-slot" data-route-map-slot="${String(key).replace(/[^\w-]/g, '')}"></div>`,

    /**
     * routes: Map of key → { store: [lat,lng], destination: [lat,lng], route: {path, minutes} }.
     * Maps whose key is no longer on the page are removed.
     */
    mount: (root, routes) => {
      const used = new Set();
      root.querySelectorAll('[data-route-map-slot]').forEach((slot) => {
        const key = slot.dataset.routeMapSlot;
        const info = routes.get(key);
        if (!window.L || !info) {
          slot.remove();
          return;
        }
        const drawn = routePoints(info.store, info.destination, info.route);
        if (!drawn) {
          slot.remove();
          return;
        }
        const signature = JSON.stringify([drawn.points[0], drawn.points[drawn.points.length - 1], drawn.points.length, drawn.estimated]);
        let entry = cache.get(key);
        if (entry && entry.signature !== signature) {
          entry.map.remove();
          entry = null;
        }
        if (!entry) {
          entry = build(key, info.store.map(Number), info.destination.map(Number), drawn);
          entry.signature = signature;
          cache.set(key, entry);
        }
        slot.replaceWith(entry.element);
        used.add(key);
        fit(entry);
      });
      cache.forEach((entry, key) => {
        if (!used.has(key)) {
          entry.map.remove();
          cache.delete(key);
        }
      });
    },

    /** Call when a hidden card becomes visible so its map can size itself. */
    refresh: () => cache.forEach((entry) => {
      if (entry.element.isConnected) fit(entry);
    }),
  };
})();
