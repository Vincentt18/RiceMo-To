// Money and date formatting shared by the customer, checkout, rider and kitchen pages.

/** "₱1234.50" */
export const peso = (value) => `₱${Number(value || 0).toFixed(2)}`;

/** "₱1,234.50" (thousands separators, for larger totals on the rider app). */
export const pesoGrouped = (value) => `₱${Number(value || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

/**
 * A Date from a server time. Server times are Manila time without a zone ("2026-12-05 15:30:00");
 * ISO strings with a zone are used as given. Returns null when missing or unreadable.
 */
export const parseServerDate = (value) => {
  if (!value) return null;
  const text = String(value);
  const date = new Date(text.includes('T') ? text : `${text.replace(' ', 'T')}+08:00`);
  return Number.isNaN(date.getTime()) ? null : date;
};
