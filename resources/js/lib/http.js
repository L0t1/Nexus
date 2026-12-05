/**
 * Small JSON helper for the few requests that do not go through Inertia.
 *
 * Laravel refreshes the XSRF-TOKEN cookie on every response, so reading it
 * per request stays valid after sign-in or session regeneration, unlike the
 * csrf-token meta tag which is only rendered on the first page load.
 */
function xsrfToken() {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  if (match) return decodeURIComponent(match[1]);
  return null;
}

export async function requestJson(url, { method = 'GET', body } = {}) {
  const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
  const token = xsrfToken();
  if (token) {
    headers['X-XSRF-TOKEN'] = token;
  } else {
    const meta = document.querySelector('meta[name="csrf-token"]')?.content;
    if (meta) headers['X-CSRF-TOKEN'] = meta;
  }
  if (body !== undefined) headers['Content-Type'] = 'application/json';

  const res = await fetch(url, {
    method,
    headers,
    credentials: 'same-origin',
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });

  let data = null;
  try {
    data = await res.json();
  } catch {
    data = null;
  }

  if (!res.ok) {
    const error = new Error(data?.message || `Request failed (${res.status})`);
    error.status = res.status;
    error.data = data;
    throw error;
  }
  return data;
}
