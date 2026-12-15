import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api, fmtDate, timeAgo } from '../api';
import { useAuth } from '../auth';
import { AiNote, Alert, Empty, FollowUpDialog } from '../components/ui';

export default function Inbox() {
  const { user, setUser } = useAuth();
  const [scanning, setScanning] = useState(false);
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') === 'filtered' ? 'filtered' : 'main';
  const [items, setItems] = useState(null);
  const [open, setOpen] = useState(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [follow, setFollow] = useState(null);

  const load = () => {
    setItems(null);
    api('/api/inbox' + (tab === 'filtered' ? '?filtered=1' : '')).then((d) => setItems(d.replies)).catch((e) => setError(e.message));
  };
  useEffect(load, [tab]); // eslint-disable-line

  const openId = params.get('open');
  useEffect(() => {
    if (!openId) return setOpen(null);
    api(`/api/inbox/${openId}`).then((d) => setOpen(d.reply)).catch((e) => setError(e.message));
  }, [openId]);

  const scanNow = async () => {
    setScanning(true);
    setError('');
    setNotice('');
    try {
      const r = await api('/api/scan', { method: 'POST' });
      setUser(r.user);
      if (r.error) throw new Error(r.error);
      setNotice(r.new || r.filtered || r.renotified
        ? `Found ${r.new} new recruiter mail(s)${r.filtered ? `, ${r.filtered} filtered by Gemini` : ''}${r.renotified ? `, re-sent ${r.renotified} Telegram notification(s)` : ''}.`
        : `No new recruiter mail (checked ${r.checked}).`);
      load();
    } catch (e) {
      setError(e.message);
    }
    setScanning(false);
  };

  const select = (id) => setParams(tab === 'filtered' ? { tab, open: id } : { open: id });
  const restore = async (id) => {
    await api(`/api/inbox/${id}/restore`, { method: 'POST' });
    setNotice('Moved to your recruiter inbox.');
    setParams({ open: id });
  };

  return (
    <div className="page">
      <header className="page-head">
        <div>
          <p className="eyebrow">Detected automatically{user.ai.enabled ? ' · checked by Gemini' : ''}</p>
          <h1>Recruiter inbox</h1>
        </div>
        <div className="row">
        <button className="btn ghost" onClick={scanNow} disabled={scanning || !user.gmail.connected}
          title={user.last_scan_at ? `Last checked ${timeAgo(user.last_scan_at)}` : 'Never checked'}>
          {scanning ? 'Checking inbox…' : '↻ Check inbox now'}
        </button>
        {(user.ai.connected || tab === 'filtered') && (
          <div className="chips">
            <button className={'chip' + (tab === 'main' ? ' on' : '')} onClick={() => setParams({})}>Recruiter mail</button>
            <button className={'chip' + (tab === 'filtered' ? ' on' : '')} onClick={() => setParams({ tab: 'filtered' })}>Filtered by Gemini</button>
          </div>
        )}
        </div>
      </header>
      <Alert>{error}</Alert>
      <Alert kind="ok" onClose={() => setNotice('')}>{notice}</Alert>
      {tab === 'filtered' && (
        <p className="muted small">These mails matched a buzzword (like “offer” or “congratulations”), but Gemini decided they aren't recruiter mail, so they weren't sent to Telegram.</p>
      )}

      <div className="split">
        <div className="card flush">
          {items === null ? (
            <p className="muted pad">Loading…</p>
          ) : items.length === 0 ? (
            tab === 'filtered'
              ? <Empty title="Nothing filtered">Mails Gemini rejects show up here.</Empty>
              : <Empty title="No recruiter mail yet">Replies to your mails, and mails that mention interviews, hiring, offers etc. appear here.</Empty>
          ) : (
            <ul className="list">
              {items.map((r) => (
                <li key={r.id}>
                  <button className={'list-item' + (openId === r.id ? ' sel' : '')} onClick={() => select(r.id)}>
                    <div className="li-main col">
                      <div className="row">
                        <span className={'pill ' + (r.type === 'reply' ? 'pill-green' : 'pill-amber')}>{r.type === 'reply' ? 'Reply' : 'Keyword'}</span>
                        <b className="trunc">{r.from_name || r.from}</b>
                        {r.followed_up_at && <span className="pill">Followed up</span>}
                      </div>
                      <span className="trunc">{r.subject}</span>
                      <div className="row">
                        <AiNote ai={r.ai} compact />
                        <span className="muted small trunc">{r.email ? `${r.email.company || ''} ${r.email.role ? '· ' + r.email.role : ''}` : (r.keywords || []).join(', ')}</span>
                      </div>
                    </div>
                    <span className="muted small nowrap">{timeAgo(r.received_at)}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>

        <div className="card reader">
          {!open ? (
            <p className="muted center">Select a mail to read it.</p>
          ) : (
            <>
              <div className="row-between">
                <div>
                  <h2>{open.subject}</h2>
                  <div className="muted small">
                    {open.from_name} &lt;{open.from}&gt; · {fmtDate(open.received_at)}
                  </div>
                </div>
                {open.ignored
                  ? <button className="btn ghost" onClick={() => restore(open.id)}>Not spam: move to inbox</button>
                  : <button className="btn" onClick={() => setFollow(open.id)}>↩ Follow up</button>}
              </div>
              <AiNote ai={open.ai} />
              {open.keywords?.length > 0 && (
                <div className="chips small-chips">{open.keywords.map((k) => <span key={k} className="chip static">{k}</span>)}</div>
              )}
              {open.email_id && <p><Link to={`/emails/${open.email_id}`}>View the whole conversation →</Link></p>}
              <pre className="msg-body">{open.body}</pre>
            </>
          )}
        </div>
      </div>
      {follow && (
        <FollowUpDialog base={`/api/inbox/${follow}`} onClose={() => setFollow(null)}
          onSent={(r) => { setNotice(`Follow-up sent to ${r.to}`); load(); }} />
      )}
    </div>
  );
}
