/**
 * Accès à l'API JSON interne (index.php?action=...).
 * Toutes les écritures portent le jeton CSRF.
 */

const CSRF = document.querySelector('meta[name="csrf-token"]').content;
const ENDPOINT = 'index.php';

export class ApiError extends Error {}

async function parse(res) {
  let data;
  try {
    data = await res.json();
  } catch {
    throw new ApiError(`Réponse invalide du serveur (HTTP ${res.status})`);
  }
  if (!data.ok) throw new ApiError(data.error || 'Erreur inconnue');
  return data;
}

export async function get(action, params = {}) {
  const qs = new URLSearchParams({ action, ...params });
  const res = await fetch(`${ENDPOINT}?${qs}`, { headers: { Accept: 'application/json' } });
  return parse(res);
}

export async function post(action, body = {}) {
  const res = await fetch(`${ENDPOINT}?action=${encodeURIComponent(action)}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF, Accept: 'application/json' },
    body: JSON.stringify(body),
  });
  return parse(res);
}

export async function upload(action, fields = {}) {
  const fd = new FormData();
  for (const [k, v] of Object.entries(fields)) fd.append(k, v);
  const res = await fetch(`${ENDPOINT}?action=${encodeURIComponent(action)}`, {
    method: 'POST',
    headers: { 'X-CSRF-Token': CSRF, Accept: 'application/json' },
    body: fd,
  });
  return parse(res);
}

/**
 * Requête « fire and forget » via navigator.sendBeacon : ne bloque jamais
 * la navigation (le jeton est dans le corps car sendBeacon n'accepte pas d'en-têtes).
 */
export function beacon(action, fields = {}) {
  const fd = new FormData();
  fd.append('_csrf', CSRF);
  for (const [k, v] of Object.entries(fields)) fd.append(k, v);
  const url = `${ENDPOINT}?action=${encodeURIComponent(action)}`;
  if (!navigator.sendBeacon?.(url, fd)) {
    fetch(url, { method: 'POST', body: fd, keepalive: true }).catch(() => {});
  }
}
