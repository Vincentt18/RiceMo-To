// Turning a map pin into a street address with OpenStreetMap Nominatim, called from the browser.
// Nominatim's usage policy allows at most one request per second, so requests wait their turn.

let queue = Promise.resolve();
let lastStartedAt = 0;

const requestNominatim = (url) => {
  const result = queue.then(async () => {
    const elapsed = Date.now() - lastStartedAt;
    if (elapsed < 1000) await new Promise((resolve) => window.setTimeout(resolve, 1000 - elapsed));
    lastStartedAt = Date.now();
    const response = await fetch(url, { headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error('Address lookup is temporarily unavailable.');
    return response.json();
  });
  queue = result.catch(() => {});
  return result;
};

/** The address at a point ({ lat, lng }). Throws when none is found or the service fails. */
export async function addressAt(point) {
  const params = new URLSearchParams({
    format: 'jsonv2',
    lat: String(point.lat),
    lon: String(point.lng),
    zoom: '18',
    addressdetails: '1',
  });
  const result = await requestNominatim(`https://nominatim.openstreetmap.org/reverse?${params}`);
  if (!result.display_name) throw new Error('No address was found for this location.');
  return String(result.display_name);
}
