// Tiny fetch wrapper for the PHP API.
//
// Auth model (see backend/src/Session.php):
// - the short-lived access token lives ONLY in memory (never localStorage), so a script injected into the page
//   can't take a long-lived login with it;
// - the refresh token is an HttpOnly cookie on /api/auth that JavaScript can't read. POST /api/auth/refresh
//   turns it into a new access token (and rotates it).
// Empty VITE_API_URL = same origin: Vite proxies /api in dev, Vercel rewrites /api to Render in production.
export const API_URL = (import.meta.env.VITE_API_URL || '').replace(/\/$/, '');

localStorage.removeItem('jobmail_token'); // old versions kept a 7-day token here

let accessToken = null;
let expiresAt = 0;

export const hasToken = () => !!accessToken;

export function setSession(data) {
  accessToken = data?.token || null;
  expiresAt = accessToken ? Date.now() + (data.expires_in || 0) * 1000 : 0;
}

class ApiError extends Error {
  constructor(message, status, code) {
    super(message);
    this.status = status;
    this.code = code;
  }
}

async function request(path, { method = 'GET', body, form, auth = true, credentials } = {}) {
  const headers = { 'X-Requested-With': 'jobmail' };
  if (auth && accessToken) headers.Authorization = `Bearer ${accessToken}`;
  let payload;
  if (form) {
    payload = form; // FormData: browser sets the multipart boundary
  } else if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  let res;
  try {
    res = await fetch(API_URL + path, { method, headers, body: payload, credentials: credentials || 'same-origin' });
  } catch {
    throw new ApiError('Cannot reach the server. Is the API running?', 0, 'network');
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(data.error || `Request failed (${res.status})`, res.status, data.code);
  return data;
}

// One refresh at a time, also across tabs (Web Locks), so tabs don't race to rotate the same cookie.
let refreshing = null;
export function refreshSession() {
  if (!refreshing) {
    const run = () => request('/api/auth/refresh', { method: 'POST', auth: false, credentials: 'include' });
    const locked = navigator.locks ? navigator.locks.request('jobmail-refresh', run) : run();
    refreshing = locked
      .then((data) => {
        setSession(data);
        return data;
      })
      .finally(() => {
        refreshing = null;
      });
  }
  return refreshing;
}

/** Ends the session on the server and clears the cookie. Never throws. */
export async function serverLogout() {
  try {
    await request('/api/auth/logout', { method: 'POST', credentials: 'include' });
  } catch {
    /* already gone */
  }
  setSession(null);
}

const AUTH_PATHS = ['/api/auth/login', '/api/auth/register', '/api/auth/refresh', '/api/auth/logout'];

export async function api(path, opts = {}) {
  const isAuthCall = AUTH_PATHS.includes(path);
  if (!isAuthCall && accessToken && expiresAt - Date.now() < 30_000) {
    await refreshSession().catch(() => {}); // a real failure surfaces as a 401 below
  }
  try {
    return await request(path, { ...opts, credentials: isAuthCall ? 'include' : undefined });
  } catch (e) {
    if (e.status !== 401 || isAuthCall || !accessToken) throw e;
    // Access token expired, or the session was ended. The cookie may still be good
    // (e.g. another tab of this browser logged in again), so try one refresh before giving up.
    try {
      await refreshSession();
    } catch (re) {
      setSession(null);
      window.dispatchEvent(new CustomEvent('jobmail:logout', { detail: { reason: re.message, code: re.code } }));
      throw re;
    }
    return request(path, opts);
  }
}

export function timeAgo(iso) {
  if (!iso) return '—';
  const s = Math.max(1, Math.floor((Date.now() - new Date(iso).getTime()) / 1000));
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)}m ago`;
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`;
  if (s < 86400 * 30) return `${Math.floor(s / 86400)}d ago`;
  return new Date(iso).toLocaleDateString();
}

export const fmtDate = (iso) =>
  iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—';
