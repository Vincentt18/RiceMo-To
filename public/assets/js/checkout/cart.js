// The cart as checkout sees it: read from sessionStorage (written by the menu's cart drawer)
// and turned into the item list the server prices.

const STORAGE_KEY = 'riceMotoCartSession';

/** The saved cart lines, or [] when there is none or it can't be read. */
export const readCart = () => {
  try {
    const value = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '[]');
    return Array.isArray(value) ? value.filter((item) => item && typeof item === 'object') : [];
  } catch (error) {
    console.error('Could not read the saved cart.', error);
    return [];
  }
};

/** Empties the saved cart after an order is placed. */
export const clearSavedCart = () => {
  try {
    sessionStorage.removeItem(STORAGE_KEY);
  } catch (error) {
    console.error('The order was placed, but the saved cart could not be cleared.', error);
  }
};

/** Adds an item when the cart drawer script isn't on the page (fallback). */
export const addToSavedCart = (cart, item) => {
  cart.push({ ...item, quantity: 1, addons: [], spice: 'regular' });
  sessionStorage.setItem(STORAGE_KEY, JSON.stringify(cart));
  window.dispatchEvent(new Event('riceMotoCartUpdated'));
};

/** A key for one cart line, stable while the cart doesn't change (add-ons picked at checkout use it). */
export const cartLineKey = (item, index) => {
  const signature = item.signature || [
    (item.addons || []).map((extra) => Number(extra.id)).sort((a, b) => a - b).join(','),
    item.spice || 'regular',
  ].join(':');
  return `${Number(item.id)}:${signature}:${index}`;
};

/**
 * The items to send to the server: menu item, quantity, add-on ids (from the cart plus any added
 * on this page) and spice level. Prices are never sent; the server works them out.
 * @param {object[]} cart
 * @param {Map<string, number[]>} addedAddons add-ons picked on the checkout page, by cartLineKey
 */
export const buildOrderItems = (cart, addedAddons) => cart.map((item, index) => {
  const baseAddons = (Array.isArray(item.addons) ? item.addons : [])
    .map((extra) => Number(typeof extra === 'object' ? extra.id : extra))
    .filter((id) => Number.isInteger(id) && id > 0);
  const extraAddons = addedAddons.get(cartLineKey(item, index)) || [];
  return {
    id: Number(item.id),
    quantity: Number(item.quantity),
    addons: [...new Set([...baseAddons, ...extraAddons])],
    spice: item.spice || 'regular',
  };
});

/** "Fried egg · Extra hot" for a priced line from the server's quote. */
export const lineOptionText = (line) => (line.options || []).map((option) => {
  if (option.name) return option.name;
  if (option.spice && option.spice !== 'regular') {
    return option.spice === 'extra-hot' ? 'Extra hot' : option.spice[0].toUpperCase() + option.spice.slice(1);
  }
  return '';
}).filter(Boolean).join(' · ');
