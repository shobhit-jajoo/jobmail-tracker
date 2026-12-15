import { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { api, hasToken, refreshSession, serverLogout, setSession } from './api';

const AuthContext = createContext(null);

const HEARTBEAT_MS = 30_000; // how fast an open page notices "logged in elsewhere"
const WARN_BEFORE_MS = 60_000; // idle warning shown this long before the logout
const ACTIVITY_KEY = 'jobmail_last_activity'; // shared by all tabs, so activity in one tab keeps the others alive
const ACTIVITY_EVENTS = ['mousedown', 'mousemove', 'keydown', 'scroll', 'touchstart', 'wheel'];

const channel = typeof BroadcastChannel !== 'undefined' ? new BroadcastChannel('jobmail-auth') : null;

const lastActivity = () => Number(localStorage.getItem(ACTIVITY_KEY)) || Date.now();
const markActivity = () => localStorage.setItem(ACTIVITY_KEY, String(Date.now()));

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null);
  const [loading, setLoading] = useState(true);
  const [idleMinutes, setIdleMinutes] = useState(30);
  const [notice, setNotice] = useState(''); // why the user was logged out, shown on the login page
  const [idleLeft, setIdleLeft] = useState(null); // seconds left while the idle warning is open

  const accept = useCallback((data) => {
    setSession(data);
    if (data.idle_minutes) setIdleMinutes(data.idle_minutes);
    markActivity();
    setNotice('');
    setUser(data.user);
  }, []);

  /** Local part of a logout. `tell` = also tell the other tabs. */
  const dropSession = useCallback((reason = '', tell = true) => {
    setSession(null);
    setUser(null);
    setIdleLeft(null);
    setNotice(reason);
    if (tell) channel?.postMessage({ type: 'logout', reason });
  }, []);

  const logout = useCallback(async (reason = '') => {
    await serverLogout();
    dropSession(reason);
  }, [dropSession]);

  // Boot: the HttpOnly refresh cookie (if any) gives us an access token + the user.
  const refresh = useCallback(async () => {
    try {
      if (hasToken()) {
        const { user } = await api('/api/me');
        setUser(user);
      } else {
        accept(await refreshSession());
      }
    } catch (e) {
      setUser(null);
      if (e.code && e.code.startsWith('session_') && e.code !== 'session_logout') setNotice(e.message);
    } finally {
      setLoading(false);
    }
  }, [accept]);

  useEffect(() => {
    refresh();
  }, [refresh]);

  // Logged out by the API (session ended elsewhere, idle, password changed...) or by another tab.
  useEffect(() => {
    const onLogout = (e) => dropSession(e.detail?.reason || 'Please log in again.');
    window.addEventListener('jobmail:logout', onLogout);
    const onMessage = ({ data }) => {
      if (data?.type === 'logout') dropSession(data.reason, false);
      if (data?.type === 'login') refreshSession().then(accept).catch(() => {});
    };
    channel?.addEventListener('message', onMessage);
    return () => {
      window.removeEventListener('jobmail:logout', onLogout);
      channel?.removeEventListener('message', onMessage);
    };
  }, [dropSession, accept]);

  // While logged in: heartbeat + idle timer.
  const activeSinceBeat = useRef(true);
  useEffect(() => {
    if (!user) return undefined;
    let lastWrite = 0;
    const onActivity = () => {
      activeSinceBeat.current = true;
      if (Date.now() - lastWrite > 5000) {
        lastWrite = Date.now();
        markActivity();
      }
    };
    ACTIVITY_EVENTS.forEach((ev) => window.addEventListener(ev, onActivity, { passive: true }));

    const beat = () => {
      const active = activeSinceBeat.current ? 1 : 0;
      activeSinceBeat.current = false;
      api(`/api/auth/session?active=${active}`).catch(() => {}); // a 401 logs out via jobmail:logout
    };
    const onVisible = () => document.visibilityState === 'visible' && beat();
    document.addEventListener('visibilitychange', onVisible);
    const beatTimer = setInterval(beat, HEARTBEAT_MS);

    const idleMs = idleMinutes * 60_000;
    const tick = setInterval(() => {
      const idle = Date.now() - lastActivity();
      if (idle >= idleMs) {
        logout('You were logged out after ' + idleMinutes + ' minutes of inactivity.');
      } else if (idle >= idleMs - WARN_BEFORE_MS) {
        setIdleLeft(Math.ceil((idleMs - idle) / 1000));
      } else {
        setIdleLeft(null);
      }
    }, 1000);

    return () => {
      ACTIVITY_EVENTS.forEach((ev) => window.removeEventListener(ev, onActivity));
      document.removeEventListener('visibilitychange', onVisible);
      clearInterval(beatTimer);
      clearInterval(tick);
    };
  }, [user?.id, idleMinutes, logout]); // eslint-disable-line react-hooks/exhaustive-deps

  const stayLoggedIn = () => {
    markActivity();
    activeSinceBeat.current = true;
    setIdleLeft(null);
    api('/api/auth/session?active=1').catch(() => {});
  };

  const login = async (email, password) => {
    accept(await api('/api/auth/login', { method: 'POST', body: { email, password } }));
    channel?.postMessage({ type: 'login' });
  };
  const register = async (name, email, password) => {
    accept(await api('/api/auth/register', { method: 'POST', body: { name, email, password } }));
    channel?.postMessage({ type: 'login' });
  };

  return (
    <AuthContext.Provider value={{ user, setUser, loading, login, register, logout, refresh, notice, setNotice, idleMinutes }}>
      {children}
      {user && idleLeft !== null && (
        <div className="modal-back" role="alertdialog" aria-labelledby="idle-title" aria-describedby="idle-desc">
          <div className="modal idle-modal">
            <h2 id="idle-title">Still there?</h2>
            <p id="idle-desc">
              For your security you'll be logged out in <b>{idleLeft}s</b> because there has been no activity.
            </p>
            <div className="row-end">
              <button className="btn ghost" onClick={() => logout('You logged out.')}>Log out now</button>
              <button className="btn" onClick={stayLoggedIn} autoFocus>Stay logged in</button>
            </div>
          </div>
        </div>
      )}
    </AuthContext.Provider>
  );
}

export const useAuth = () => useContext(AuthContext);
