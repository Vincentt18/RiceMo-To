// Calls to the site's /api/ endpoints. Every endpoint answers JSON, with { error } on failure
// (including an expired session, which returns 419 with a "refresh the page" message).

/**
 * Error thrown for a failed API call: the server's message, plus the field it refers to
 * (for highlighting a form input), the HTTP status and the full reply.
 */
export class ApiError extends Error {
  constructor(message, { field = '', status = 0, data = {} } = {}) {
    super(message);
    this.name = 'ApiError';
    this.field = field;
    this.status = status;
    this.data = data;
  }
}

const readReply = async (response, fallbackError) => {
  const data = await response.json().catch(() => null);
  if (!response.ok || data === null) {
    throw new ApiError(data?.error || fallbackError, { field: data?.field || '', status: response.status, data: data || {} });
  }
  return data;
};

/** POST a JSON body with the CSRF token. Resolves to the reply; throws ApiError on failure. */
export async function postJson(url, body, csrf, { fallbackError = 'Please try again in a moment.', signal } = {}) {
  const response = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf || '' },
    credentials: 'same-origin',
    body: JSON.stringify(body),
    signal,
  });
  return readReply(response, fallbackError);
}

/** POST a FormData body (file uploads) with the CSRF token. */
export async function postForm(url, formData, csrf, { fallbackError = 'Please try again in a moment.' } = {}) {
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'X-CSRF-Token': csrf || '' },
    credentials: 'same-origin',
    body: formData,
  });
  return readReply(response, fallbackError);
}

/** GET a JSON reply, never from the browser cache. */
export async function getJson(url, { fallbackError = 'Please try again in a moment.' } = {}) {
  const response = await fetch(url, { cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'application/json' } });
  return readReply(response, fallbackError);
}
