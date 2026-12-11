// Making text safe to insert into HTML built with template strings.

/** Text safe to place between HTML tags. null and undefined become ''. */
export const escapeHtml = (value) => {
  const element = document.createElement('span');
  element.textContent = value === null || value === undefined ? '' : String(value);
  return element.innerHTML;
};

/** Text safe to place inside a quoted HTML attribute (also escapes both quote marks). */
export const escapeAttribute = (value) => escapeHtml(value).replaceAll('"', '&quot;').replaceAll("'", '&#39;');
