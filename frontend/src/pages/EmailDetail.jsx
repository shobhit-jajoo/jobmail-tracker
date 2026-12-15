import { useEffect, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';
import { api, fmtDate } from '../api';
import { AiNote, Alert, FollowUpDialog, StatusBadge } from '../components/ui';

export default function EmailDetail() {
  const { id } = useParams();
  const nav = useNavigate();
  const { state } = useLocation();
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState(state?.justSent ? 'Mail sent! We will notify you on Telegram when the recruiter replies.' : '');
  const [follow, setFollow] = useState(false);

  const load = () => api(`/api/emails/${id}`).then(setData).catch((e) => setError(e.message));
  useEffect(() => { load(); }, [id]); // eslint-disable-line

  const remove = async () => {
    if (!confirm('Delete this mail from the tracker? (It stays in your Gmail.)')) return;
    await api(`/api/emails/${id}`, { method: 'DELETE' });
    nav('/emails');
  };

  if (error) return <div className="page"><Alert>{error}</Alert></div>;
  if (!data) return <div className="page"><p className="muted">Loading…</p></div>;
  const { email, replies } = data;

  // one chronological thread: original, replies, follow-ups
  const thread = [
    { kind: 'out', at: email.sent_at, title: 'You wrote', subject: email.subject, body: email.body, extra: email.attachment_name && `📎 ${email.attachment_name}` },
    ...replies.map((r) => ({ kind: 'in', at: r.received_at, title: `${r.from_name || r.from} replied`, subject: r.subject, body: r.body, ai: r.ai })),
    ...(email.followups || []).map((f) => ({ kind: 'out', at: f.sent_at, title: `Follow-up${f.via === 'telegram' ? ' (sent from Telegram)' : ''}`, subject: f.subject, body: f.body })),
  ].sort((a, b) => new Date(a.at) - new Date(b.at));

  return (
    <div className="page">
      <Link to="/emails" className="small">← Sent mails</Link>
      <header className="page-head">
        <div>
          <p className="eyebrow">{email.company || 'Recruiter mail'}{email.role ? ' · ' + email.role : ''}</p>
          <h1>{email.subject}</h1>
          <div className="row muted">
            <StatusBadge status={email.status} />
            <span>to {email.recruiter_name ? `${email.recruiter_name} <${email.to}>` : email.to}</span>
          </div>
        </div>
        <div className="row">
          <button className="btn ghost danger" onClick={remove}>Delete</button>
          <button className="btn" onClick={() => setFollow(true)}>↩ Send follow-up</button>
        </div>
      </header>
      <Alert kind="ok" onClose={() => setNotice('')}>{notice}</Alert>

      <ol className="thread">
        {thread.map((m, i) => (
          <li key={i} className={'msg msg-' + m.kind}>
            <div className="msg-head">
              <b>{m.title}</b>
              <span className="muted small">{fmtDate(m.at)}</span>
            </div>
            <div className="msg-subj">{m.subject}</div>
            <pre className="msg-body">{m.body}</pre>
            {m.extra && <div className="muted small">{m.extra}</div>}
            {m.ai && <AiNote ai={m.ai} />}
          </li>
        ))}
      </ol>
      {replies.length === 0 && (
        <p className="muted center">No reply yet. The inbox is checked automatically every few minutes — you will get a Telegram message as soon as they answer.</p>
      )}
      {follow && (
        <FollowUpDialog base={`/api/emails/${id}`} onClose={() => setFollow(false)}
          onSent={(r) => { setNotice(`Follow-up sent to ${r.to}`); load(); }} />
      )}
    </div>
  );
}
