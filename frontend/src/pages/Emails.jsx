import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, timeAgo } from '../api';
import { Alert, Empty, FollowUpDialog, StatusBadge } from '../components/ui';

const FILTERS = [
  ['', 'All'],
  ['sent', 'Awaiting reply'],
  ['followed_up', 'Followed up'],
  ['replied', 'Replied'],
];

export default function Emails() {
  const [status, setStatus] = useState('');
  const [q, setQ] = useState('');
  const [emails, setEmails] = useState(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [followFor, setFollowFor] = useState(null);

  const load = () => {
    const p = new URLSearchParams();
    if (status) p.set('status', status);
    if (q.trim()) p.set('q', q.trim());
    api('/api/emails?' + p).then((d) => setEmails(d.emails)).catch((e) => setError(e.message));
  };
  useEffect(() => {
    const t = setTimeout(load, q ? 300 : 0);
    return () => clearTimeout(t);
  }, [status, q]); // eslint-disable-line

  return (
    <div className="page">
      <header className="page-head">
        <div>
          <p className="eyebrow">Outbox</p>
          <h1>Sent mails</h1>
        </div>
        <Link to="/compose" className="btn">✎ New mail</Link>
      </header>
      <Alert>{error}</Alert>
      <Alert kind="ok" onClose={() => setNotice('')}>{notice}</Alert>

      <div className="toolbar">
        <div className="chips">
          {FILTERS.map(([v, l]) => (
            <button key={v} className={'chip' + (status === v ? ' on' : '')} onClick={() => setStatus(v)}>{l}</button>
          ))}
        </div>
        <input className="search" placeholder="Search company, role, email…" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Search sent mails" />
      </div>

      {emails === null ? (
        <p className="muted">Loading…</p>
      ) : emails.length === 0 ? (
        <Empty title="No mails here">Send your first recruiter mail from <Link to="/compose">Compose</Link>.</Empty>
      ) : (
        <div className="card flush">
          <table className="table">
            <thead>
              <tr>
                <th>Company / role</th>
                <th>Recruiter</th>
                <th>Status</th>
                <th>Sent</th>
                <th aria-label="Actions" />
              </tr>
            </thead>
            <tbody>
              {emails.map((e) => (
                <tr key={e.id}>
                  <td>
                    <Link to={`/emails/${e.id}`} className="strong">{e.company || '—'}</Link>
                    <div className="muted small trunc">{e.role || e.subject}</div>
                  </td>
                  <td>
                    {e.recruiter_name || <span className="muted">—</span>}
                    <div className="muted small">{e.to}</div>
                  </td>
                  <td>
                    <StatusBadge status={e.status} />
                    {e.reply_count > 0 && <div className="muted small">{e.reply_count} repl{e.reply_count > 1 ? 'ies' : 'y'}</div>}
                    {e.followup_count > 0 && <div className="muted small">{e.followup_count} follow-up{e.followup_count > 1 ? 's' : ''}</div>}
                  </td>
                  <td className="muted">{timeAgo(e.sent_at)}</td>
                  <td className="right">
                    <button className="btn small ghost" onClick={() => setFollowFor(e.id)}>Follow up</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {followFor && (
        <FollowUpDialog base={`/api/emails/${followFor}`} onClose={() => setFollowFor(null)}
          onSent={(r) => { setNotice(`Follow-up sent to ${r.to}`); load(); }} />
      )}
    </div>
  );
}
