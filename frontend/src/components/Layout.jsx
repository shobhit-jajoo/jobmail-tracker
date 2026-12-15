import { NavLink } from 'react-router-dom';
import { useAuth } from '../auth';

const NAV = [
  { to: '/', label: 'Dashboard', icon: '◧', end: true },
  { to: '/compose', label: 'Compose', icon: '✎' },
  { to: '/emails', label: 'Sent mails', icon: '↗' },
  { to: '/inbox', label: 'Recruiter inbox', icon: '↙' },
  { to: '/settings', label: 'Settings', icon: '⚙' },
];

export default function Layout({ children }) {
  const { user, logout } = useAuth();
  const ready = user.gmail.connected && user.telegram.linked;
  return (
    <div className="shell">
      <aside className="side">
        <div className="brand">
          <span className="brand-mark" aria-hidden>✉</span>
          <div>
            <div className="brand-name">JobMail</div>
            <div className="brand-sub">recruiter tracker</div>
          </div>
        </div>
        <nav>
          {NAV.map((n) => (
            <NavLink key={n.to} to={n.to} end={n.end} className={({ isActive }) => 'nav-link' + (isActive ? ' active' : '')}>
              <span className="nav-icon" aria-hidden>{n.icon}</span>
              {n.label}
            </NavLink>
          ))}
        </nav>
        <div className="side-foot">
          <div className="conn">
            <span className={'dot ' + (user.gmail.connected ? 'on' : 'off')} /> Gmail {user.gmail.connected ? 'connected' : 'not connected'}
          </div>
          <div className="conn">
            <span className={'dot ' + (user.telegram.linked ? 'on' : 'off')} /> Telegram {user.telegram.linked ? 'linked' : 'not linked'}
          </div>
          {!ready && <NavLink to="/settings" className="side-cta">Finish setup →</NavLink>}
          <div className="me">
            <div>
              <div className="me-name">{user.name}</div>
              <div className="me-mail">{user.email}</div>
            </div>
            <button className="link-btn" onClick={() => logout()}>Log out</button>
          </div>
        </div>
      </aside>
      <main className="main">{children}</main>
    </div>
  );
}
