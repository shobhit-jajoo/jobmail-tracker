import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, timeAgo } from '../api';
import { useAuth } from '../auth';
import { Alert, Empty } from '../components/ui';

export default function Dashboard() {
  const { user, setUser } = useAuth();
  const [stats, setStats] = useState(null);
  const [recent, setRecent] = useState([]);
  const [scan, setScan] = useState({ busy: false, msg: '', err: '' });

  const load = () => {
    api('/api/stats').then(setStats).catch(() => {});
    api('/api/inbox').then((d) => setRecent(d.replies.slice(0, 5))).catch(() => {});
  };
  useEffect(load, []);

  const scanNow = async () => {
    setScan({ busy: true, msg: '', err: '' });
    try {
      const r = await api('/api/scan', { method: 'POST' });
      setUser(r.user);
      if (r.error) throw new Error(r.error);
      setScan({ busy: false, msg: `Checked ${r.checked} new mail(s) — ${r.new} from recruiters${r.filtered ? `, ${r.filtered} filtered out by Gemini` : ''}${r.reminders ? `, ${r.reminders} reminder(s) sent` : ''}${r.renotified ? `, ${r.renotified} Telegram notification(s) re-sent` : ''}.`, err: '' });
      load();
    } catch (e) {
      setScan({ busy: false, msg: '', err: e.message });
    }
  };

  const steps = [
    { done: user.gmail.connected, label: 'Connect your Gmail', to: '/settings' },
    { done: user.telegram.linked, label: 'Link the Telegram bot', to: '/settings' },
    { done: (stats?.sent ?? 0) > 0, label: 'Send your first recruiter mail', to: '/compose' },
  ];
  const max = Math.max(1, ...(stats?.daily || []).map((d) => d.sent));

  return (
    <div className="page">
      <header className="page-head">
        <div>
          <p className="eyebrow">Hello, {user.name.split(' ')[0]}</p>
          <h1>Your job hunt at a glance</h1>
        </div>
        <div className="row">
          <button className="btn ghost" onClick={scanNow} disabled={scan.busy || !user.gmail.connected}>
            {scan.busy ? 'Checking inbox…' : '↻ Check inbox now'}
          </button>
          <Link to="/compose" className="btn">✎ New mail</Link>
        </div>
      </header>

      <Alert kind="ok" onClose={() => setScan({ ...scan, msg: '' })}>{scan.msg}</Alert>
      <Alert onClose={() => setScan({ ...scan, err: '' })}>{scan.err}</Alert>
      {user.last_scan_error && <Alert>Last inbox check failed: {user.last_scan_error}</Alert>}

      {steps.some((s) => !s.done) && (
        <section className="card setup">
          <h2>Get set up</h2>
          <ol className="checklist">
            {steps.map((s) => (
              <li key={s.label} className={s.done ? 'done' : ''}>
                <span className="tick" aria-hidden>{s.done ? '✓' : ''}</span>
                {s.done ? s.label : <Link to={s.to}>{s.label}</Link>}
              </li>
            ))}
          </ol>
        </section>
      )}

      <section className="tiles">
        <Tile label="Mails sent" value={stats?.sent} />
        <Tile label="Replied" value={stats?.replied} accent="green" />
        <Tile label="Reply rate" value={stats ? stats.reply_rate + '%' : null} />
        <Tile label="Awaiting reply" value={stats?.awaiting} accent="amber" />
        <Tile label="Follow-ups sent" value={stats?.followups} />
      </section>

      <div className="grid-2">
        <section className="card">
          <h2>Mails sent · last 14 days</h2>
          <div className="bars" role="img" aria-label="Bar chart of mails sent per day over the last 14 days">
            {(stats?.daily || []).map((d) => (
              <div key={d.date} className="bar-col" title={`${d.date}: ${d.sent} sent`}>
                <span className="bar-val">{d.sent || ''}</span>
                <div className="bar" style={{ height: `${(d.sent / max) * 100}%` }} />
                <span className="bar-lbl">{new Date(d.date + 'T00:00:00').getDate()}</span>
              </div>
            ))}
          </div>
        </section>

        <section className="card">
          <div className="row-between">
            <h2>Latest recruiter mail</h2>
            <Link to="/inbox" className="small">See all →</Link>
          </div>
          {recent.length === 0 ? (
            <Empty title="Nothing yet">
              Replies to your mails and messages mentioning interviews, hiring, offers… show up here.
              {user.last_scan_at && <> Last checked {timeAgo(user.last_scan_at)}.</>}
            </Empty>
          ) : (
            <ul className="list">
              {recent.map((r) => (
                <li key={r.id}>
                  <Link to={r.email_id ? `/emails/${r.email_id}` : `/inbox?open=${r.id}`} className="list-item">
                    <div className="li-main">
                      <span className={'pill ' + (r.type === 'reply' ? 'pill-green' : 'pill-amber')}>{r.type === 'reply' ? 'Reply' : 'Keyword'}</span>
                      <b className="nowrap">{r.from_name || r.from}</b>
                      <span className="muted trunc">{r.subject}</span>
                    </div>
                    <span className="muted small nowrap">{timeAgo(r.received_at)}</span>
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </div>
  );
}

function Tile({ label, value, accent }) {
  return (
    <div className={'tile ' + (accent ? 'tile-' + accent : '')}>
      <div className="tile-val">{value ?? '–'}</div>
      <div className="tile-lbl">{label}</div>
    </div>
  );
}
