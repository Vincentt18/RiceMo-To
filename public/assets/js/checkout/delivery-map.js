// The checkout map (Leaflet): the kitchen, a draggable delivery pin, and the route between them.
// Leaflet is a classic script loaded before this module (window.L); without it the map is hidden
// and customers type their address instead.

/**
 * @param {{
 *   store: { lat: number, lng: number },
 *   statusLabel: HTMLElement,
 *   onMapClick: (point: {lat: number, lng: number}) => void,
 *   onPinDragged: (point: {lat: number, lng: number}) => void,
 * }} options
 */
export function createDeliveryMap({ store, statusLabel, onMapClick, onPinDragged }) {
  const L = window.L;
  const mapWrap = document.querySelector('.checkout-map-wrap');
  if (!L || !mapWrap) {
    if (mapWrap) mapWrap.hidden = true;
    statusLabel.textContent = 'The map is unavailable. You can type your address and we’ll try to find it.';
    return { setPin() {}, showRoute() {}, refreshSize() {} };
  }

  const storePoint = [Number(store.lat), Number(store.lng)];
  const mobile = window.matchMedia('(max-width: 768px)').matches;
  const map = L.map('delivery-map', {
    scrollWheelZoom: false,
    dragging: !mobile,
    touchZoom: !mobile,
  }).setView(storePoint, 12);
  // Map images: provider set on the server (see src/includes/map_config.php).
  const tiles = window.RiceMotoMapTiles || {};
  L.tileLayer(tiles.url || 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: Number(tiles.maxZoom) || 19,
    attribution: tiles.attribution || '&copy; OpenStreetMap contributors',
  }).addTo(map);
  L.marker(storePoint).addTo(map).bindPopup('Rice Mo’To kitchen');
  map.on('click', (event) => onMapClick({ lat: event.latlng.lat, lng: event.latlng.lng }));
  // On phones the map only moves after a tap on its overlay, so the page still scrolls.
  document.querySelector('[data-map-overlay]')?.addEventListener('click', (event) => {
    map.dragging.enable();
    map.touchZoom.enable();
    map.invalidateSize();
    event.currentTarget.classList.add('is-active');
    event.currentTarget.textContent = 'Map active · use two fingers to move';
  });

  let marker = null;
  let routeLine = null;
  let routeKey = '';
  let fittedPin = '';

  /** Moves (or places) the delivery pin. moveView = false when a route will frame the trip instead. */
  const setPin = (point, zoom = 16, moveView = true) => {
    if (!point || !Number.isFinite(Number(point.lat)) || !Number.isFinite(Number(point.lng))) return;
    const latLng = { lat: Number(point.lat), lng: Number(point.lng) };
    if (!marker) {
      marker = L.marker(latLng, { draggable: true }).addTo(map);
      marker.on('dragend', () => {
        const moved = marker.getLatLng();
        onPinDragged({ lat: moved.lat, lng: moved.lng });
      });
    } else {
      marker.setLatLng(latLng);
    }
    if (moveView) map.setView(latLng, Math.max(map.getZoom(), zoom));
  };

  /**
   * Line from the kitchen to the pin: the road route when the routing service returned one,
   * otherwise a dashed straight line (the distance is then an estimate). Pass quote = null to clear.
   */
  const showRoute = (quote, pin) => {
    if (!quote || quote.distance_km === null || !pin) {
      if (routeLine) routeLine.remove();
      routeLine = null;
      routeKey = '';
      return;
    }
    const path = Array.isArray(quote.route_path)
      ? quote.route_path.filter((point) => Array.isArray(point) && Number.isFinite(Number(point[0])) && Number.isFinite(Number(point[1])))
        .map((point) => [Number(point[0]), Number(point[1])])
      : [];
    const estimated = path.length < 2;
    const points = estimated ? [storePoint, [pin.lat, pin.lng]] : path;
    const key = `${estimated}:${points.length}:${points[0]}:${points[points.length - 1]}`;
    if (key === routeKey) return;
    const pinKey = String(points[points.length - 1]);
    const pinMoved = pinKey !== fittedPin;
    fittedPin = pinKey;
    routeKey = key;
    if (routeLine) routeLine.remove();
    routeLine = L.polyline(points, {
      color: '#d97706',
      weight: 5,
      opacity: 0.85,
      dashArray: estimated ? '8 10' : null,
      lineCap: 'round',
      lineJoin: 'round',
      interactive: false,
    }).addTo(map);
    // Show the whole trip, but only when the pin changed, so a promo or cart change
    // does not undo the customer's own zoom.
    if (pinMoved) {
      const bounds = L.latLngBounds([...points, storePoint]);
      const fit = () => {
        map.invalidateSize({ pan: false });
        map.fitBounds(bounds, { padding: [36, 36], maxZoom: 17, animate: false });
      };
      // A zoom animation that is still running (from moving the pin) would undo the fit.
      if (map._animatingZoom) map.once('zoomend', fit);
      else fit();
    }
  };

  /** Call after the map's container is shown again. */
  const refreshSize = () => window.setTimeout(() => map.invalidateSize(), 50);

  return { setPin, showRoute, refreshSize };
}
