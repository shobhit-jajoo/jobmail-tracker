import { useEffect, useRef, useState } from 'react';
import { api, fmtDate, timeAgo } from '../api';
import { useAuth } from '../auth';
import QRCode from 'qrcode';
import { Alert } from '../components/ui';
import { loadResume, pickResume, savedResume } from '../resumeStore';

function useMsg() {
  const [m, setM] = useState({ ok: '', err: '' });
  return [m, (ok = '', err = '') => setM({ ok, err })];
}

export default function Settings() {
  return (
    <div className="page narrow">
      <header className="page-head">
        <div>
          <p className="eyebrow">Connections & preferences</p>
          <h1>Settings</h1>
        </div>
      </header>
      <GmailCard />
      <TelegramCard />
      <TransportCard />
      <GeminiCard />
      <ResumeCard />
      <FollowUpCard />
      <SecurityCard />
    </div>
  );
}

const CATEGORY = {
  interview: 'Interview', offer: 'Offer', assessment: 'Assessment', application_update: 'Application update',
  rejection: 'Rejection', recruiter_outreach: 'Recruiter outreach', auto_reply: 'Auto-reply', other_job: 'Job related', not_job: 'Not job related',
};

function GeminiCard() {
  const { user, setUser } = useAuth();
  const ai = user.ai;
  const [key, setKey] = useState('');
  const [models, setModels] = useState([]);
  const [busy, setBusy] = useState('');
  const [test, setTest] = useState(null);
  const [msg, setMsg] = useMsg();

  useEffect(() => {
    if (ai.connected) api('/api/ai/models').then((d) => setModels(d.models)).catch((e) => setMsg('', e.message));
  }, [ai.connected]); // eslint-disable-line

  const run = async (label, fn) => {
    setBusy(label);
    setMsg();
    try {
      await fn();
    } catch (e) {
      setMsg('', e.message);
    }
    setBusy('');
  };
  const connect = (e) => {
    e.preventDefault();
    run('connect', async () => {
      const r = await api('/api/ai/connect', { method: 'POST', body: { api_key: key } });
      setUser(r.user);
      setModels(r.models);
      setKey('');
      setMsg(`Key works — ${r.models.length} models available. Smart mode is on.`);
    });
  };
  const update = (body) => run('update', async () => {
    const r = await api('/api/ai', { method: 'PUT', body });
    setUser(r.user);
  });
  const runTest = () => run('test', async () => {
    setTest(null);
    setTest(await api('/api/ai/test', { method: 'POST' }));
  });
  const disconnect = () => run('disconnect', async () => {
    const r = await api('/api/ai/disconnect', { method: 'POST' });
    setUser(r.user);
    setModels([]);
    setTest(null);
  });

  return (
    <section className="card">
      <div className="row-between">
        <h2>✨ Gemini smart mode</h2>
        <span className={'badge ' + (ai.connected && ai.enabled ? 'st-replied' : 'st-sent')}>
          {ai.connected ? (ai.enabled ? 'On' : 'Paused') : 'Off'}
        </span>
      </div>
      <Alert kind="ok">{msg.ok}</Alert>
      <Alert>{msg.err}</Alert>
      <ul className="ai-list">
        <li><b>Double-checks buzzword mails</b> (offer, recruit, congratulations…) so shopping “offers” and newsletters don't reach your Telegram.</li>
        <li><b>Summarises</b> each recruiter mail and labels it: interview, offer, assessment, rejection…</li>
        <li><b>Writes the follow-up</b> from the whole conversation when a reply is expected. The Telegram button sends that draft.</li>
      </ul>

      {!ai.connected ? (
        <form onSubmit={connect}>
          <p className="hint">
            Get a free key at <a href="https://aistudio.google.com/apikey" target="_blank" rel="noreferrer">aistudio.google.com/apikey</a>.
            It is stored encrypted and only used for your own mails.
          </p>
          <div className="row">
            <input className="grow" type="password" value={key} onChange={(e) => setKey(e.target.value)} placeholder="Gemini API key" autoComplete="off" required />
            <button className="btn" disabled={!!busy}>{busy === 'connect' ? 'Checking key…' : 'Connect Gemini'}</button>
          </div>
        </form>
      ) : (
        <>
          <div className="two">
            <label className="field">
              <span>Model</span>
              <select value={ai.model || ''} onChange={(e) => update({ model: e.target.value })} disabled={!models.length}>
                {!models.some((m) => m.id === ai.model) && <option value={ai.model}>{ai.model}</option>}
                {models.map((m) => <option key={m.id} value={m.id}>{m.name} ({m.id})</option>)}
              </select>
              <small className="hint">“Flash” models are fast and cheap, which suits sorting mail.</small>
            </label>
            <label className="field">
              <span>Smart mode</span>
              <label className="switch">
                <input type="checkbox" checked={ai.enabled} onChange={(e) => update({ enabled: e.target.checked })} />
                <span>{ai.enabled ? 'On — new mails go through Gemini' : 'Paused — keyword matching only'}</span>
              </label>
            </label>
          </div>
          <div className="row">
            <button className="btn ghost" onClick={runTest} disabled={!!busy}>{busy === 'test' ? 'Asking Gemini…' : 'Test with sample mails'}</button>
            <button className="btn ghost danger" onClick={disconnect} disabled={!!busy}>Remove key</button>
          </div>
          {test && (
            <div className="ai-test">
              <p className="muted small">{test.model} answered in {test.seconds}s</p>
              {[['Interview invite', test.interview_mail], ['Shopping “Congratulations! offer”', test.promo_mail]].map(([label, r]) => (
                <div key={label} className="ai-test-row">
                  <b>{label}</b>
                  <span className={'pill ' + (r.is_recruiter ? 'pill-green' : 'pill-amber')}>{r.is_recruiter ? 'Recruiter mail → notify' : 'Filtered out'}</span>
                  <span className="muted small">{CATEGORY[r.category] || r.category} · {Math.round(r.confidence * 100)}%</span>
                  <div className="small">{r.summary}</div>
                </div>
              ))}
            </div>
          )}
        </>
      )}
    </section>
  );
}

function GmailCard() {
  const { user, setUser } = useAuth();
  const [address, setAddress] = useState(user.gmail.address || '');
  const [pass, setPass] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useMsg();

  const connect = async (e) => {
    e.preventDefault();
    setBusy(true);
    setMsg();
    try {
      const r = await api('/api/gmail/connect', { method: 'POST', body: { address, app_password: pass } });
      setUser(r.user);
      setPass('');
      setMsg('Gmail connected — login to your inbox worked.');
    } catch (err) {
      setMsg('', err.message);
    }
    setBusy(false);
  };
  const disconnect = async () => {
    const r = await api('/api/gmail/disconnect', { method: 'POST' });
    setUser(r.user);
  };

  return (
    <section className="card">
      <div className="row-between">
        <h2>1 · Gmail</h2>
        <span className={'badge ' + (user.gmail.connected ? 'st-replied' : 'st-sent')}>{user.gmail.connected ? 'Connected' : 'Not connected'}</span>
      </div>
      <Alert kind="ok">{msg.ok}</Alert>
      <Alert>{msg.err}</Alert>
      {user.gmail.connected ? (
        <div className="row-between">
          <p>Sending and tracking as <b>{user.gmail.address}</b>.</p>
          <button className="btn ghost danger" onClick={disconnect}>Disconnect</button>
        </div>
      ) : (
        <form onSubmit={connect}>
          <details className="howto">
            <summary>How do I get an App Password?</summary>
            <ol>
              <li>Turn on <b>2-Step Verification</b> in your Google Account (Security).</li>
              <li>Open <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noreferrer">myaccount.google.com/apppasswords</a>, type a name like “JobMail” and click <b>Create</b>.</li>
              <li>Copy the 16-letter password and paste it below. (IMAP is on by default for Gmail.)</li>
            </ol>
          </details>
          <div className="two">
            <label className="field">
              <span>Gmail address</span>
              <input type="email" required value={address} onChange={(e) => setAddress(e.target.value)} placeholder="you@gmail.com" />
            </label>
            <label className="field">
              <span>App Password</span>
              <input type="password" required value={pass} onChange={(e) => setPass(e.target.value)} placeholder="abcd efgh ijkl mnop" autoComplete="off" />
            </label>
          </div>
          <button className="btn" disabled={busy}>{busy ? 'Checking login…' : 'Connect Gmail'}</button>
          <p className="hint">Your App Password is stored encrypted (AES-256) and only used to send mail and read your inbox.</p>
        </form>
      )}
    </section>
  );
}

function TelegramCard() {
  const { user, setUser } = useAuth();
  const [link, setLink] = useState(null);
  const [msg, setMsg] = useMsg();
  const timer = useRef(null);

  useEffect(() => () => clearInterval(timer.current), []);
  useEffect(() => {
    if (user.telegram.linked) {
      clearInterval(timer.current);
      setLink(null);
    }
  }, [user.telegram.linked]);

  const [qr, setQr] = useState('');

  const start = async () => {
    setMsg();
    try {
      const r = await api('/api/telegram/link', { method: 'POST' });
      setLink(r);
      setQr(await QRCode.toDataURL(r.url, { width: 220, margin: 1, color: { dark: '#1f2a44', light: '#ffffff' } }));
      let tries = 0;
      clearInterval(timer.current);
      timer.current = setInterval(async () => {
        if (++tries > 60) return clearInterval(timer.current);
        try {
          const s = await api('/api/telegram/status');
          if (s.user.telegram.linked) {
            setUser(s.user);
            setMsg('Telegram linked! Check the bot for a welcome message.');
          }
        } catch { /* keep polling */ }
      }, 3000);
    } catch (e) {
      setMsg('', e.message);
    }
  };
  const test = async () => {
    setMsg();
    try {
      await api('/api/telegram/test', { method: 'POST' });
      setMsg('Test message sent — check Telegram.');
    } catch (e) {
      setMsg('', e.message);
    }
  };
  const unlink = async () => {
    const r = await api('/api/telegram/unlink', { method: 'POST' });
    setUser(r.user);
  };

  return (
    <section className="card">
      <div className="row-between">
        <h2>2 · Telegram notifications</h2>
        <span className={'badge ' + (user.telegram.linked ? 'st-replied' : 'st-sent')}>{user.telegram.linked ? 'Linked' : 'Not linked'}</span>
      </div>
      <Alert kind="ok">{msg.ok}</Alert>
      <Alert>{msg.err}</Alert>
      {user.telegram.linked ? (
        <div className="row-between">
          <p>Notifications go to <b>{user.telegram.username ? '@' + user.telegram.username : 'your Telegram'}</b>.</p>
          <div className="row">
            <button className="btn ghost" onClick={test}>Send test</button>
            <button className="btn ghost danger" onClick={unlink}>Unlink</button>
          </div>
        </div>
      ) : (
        <>
          <p>When a recruiter writes to you, the bot sends you who it is, the company, the subject and a preview — plus a <b>one-tap follow-up link</b>.</p>
          {!link ? (
            <button className="btn" onClick={start}>Connect Telegram</button>
          ) : (
            <div className="tg-connect">
              <div className="tg-option">
                <h3>💻 On this computer</h3>
                <p className="hint">Opens the Telegram app. Press <b>Start</b> in the chat with @{link.bot}.</p>
                <a className="btn" href={`tg://resolve?domain=${link.bot}&start=${link.code}`}>Open Telegram app</a>
                <p className="hint">No desktop app? <a href={link.url} target="_blank" rel="noreferrer">Open Telegram Web</a></p>
              </div>
              <div className="tg-or">or</div>
              <div className="tg-option">
                <h3>📱 On your phone</h3>
                <p className="hint">Scan with the phone camera, then press <b>Start</b>.</p>
                {qr && <img className="qr" src={qr} width="180" height="180" alt={`QR code for ${link.url}`} />}
              </div>
              <p className="hint tg-wait">Waiting for you to press Start… The link works once and expires in 30 minutes.{' '}
                <button className="link-btn" onClick={start}>New link</button></p>
            </div>
          )}
        </>
      )}
    </section>
  );
}

function TransportCard() {
  const { user, setUser } = useAuth();
  const s = user.settings;
  const [transport, setTransport] = useState(s.transport);
  const [url, setUrl] = useState(s.relay_url || '');
  const [secret, setSecret] = useState('');
  const [msg, setMsg] = useMsg();

  const save = async () => {
    setMsg();
    try {
      const r = await api('/api/settings', { method: 'PUT', body: { transport, relay_url: url, relay_secret: secret } });
      setUser(r.user);
      setSecret('');
      setMsg('Saved.');
    } catch (e) {
      setMsg('', e.message);
    }
  };
  const test = async () => {
    setMsg();
    try {
      const r = await api('/api/gmail/test-relay', { method: 'POST' });
      setMsg(`Relay works — it sends as ${r.email}.`);
    } catch (e) {
      setMsg('', e.message);
    }
  };

  return (
    <section className="card">
      <h2>3 · How mail is sent</h2>
      <Alert kind="ok">{msg.ok}</Alert>
      <Alert>{msg.err}</Alert>
      <div className="radios">
        <label className={'radio' + (transport === 'smtp' ? ' on' : '')}>
          <input type="radio" name="tr" checked={transport === 'smtp'} onChange={() => setTransport('smtp')} />
          <div><b>Gmail SMTP</b><div className="muted small">Direct, uses your App Password. Works locally and on hosts that allow SMTP.</div></div>
        </label>
        <label className={'radio' + (transport === 'relay' ? ' on' : '')}>
          <input type="radio" name="tr" checked={transport === 'relay'} onChange={() => setTransport('relay')} />
          <div><b>Apps Script relay</b><div className="muted small">Needed when the server blocks SMTP (Render free tier). Sends through your own Google account over HTTPS.</div></div>
        </label>
      </div>
      {transport === 'relay' && (
        <>
          <p className="hint">Deploy <code>backend/relay/Code.gs</code> as a Google Apps Script web app (steps are at the top of that file), then paste its URL and secret here.</p>
          <label className="field">
            <span>Relay web app URL</span>
            <input value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://script.google.com/macros/s/…/exec" />
          </label>
          <label className="field">
            <span>Relay secret {s.relay_secret_set && <em className="muted">(saved — leave empty to keep)</em>}</span>
            <input type="password" value={secret} onChange={(e) => setSecret(e.target.value)} autoComplete="off" />
          </label>
        </>
      )}
      <div className="row">
        <button className="btn" onClick={save}>Save</button>
        {transport === 'relay' && s.relay_url && <button className="btn ghost" onClick={test}>Test relay</button>}
      </div>
    </section>
  );
}

function FollowUpCard() {
  const { user, setUser } = useAuth();
  const s = user.settings;
  const [f, setF] = useState({
    followup_days: s.followup_days,
    nudge_template: s.nudge_template,
    reply_template: s.reply_template,
    keywords: (s.keywords || []).join(', '),
  });
  const [msg, setMsg] = useMsg();
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });

  const save = async (e) => {
    e.preventDefault();
    setMsg();
    try {
      const r = await api('/api/settings', { method: 'PUT', body: f });
      setUser(r.user);
      setMsg('Saved.');
    } catch (err) {
      setMsg('', err.message);
    }
  };

  return (
    <form className="card" onSubmit={save}>
      <h2>4 · Follow-ups & detection</h2>
      <Alert kind="ok">{msg.ok}</Alert>
      <Alert>{msg.err}</Alert>
      <label className="field inline">
        <span>Remind me on Telegram if there is no reply after</span>
        <input type="number" min={1} max={30} value={f.followup_days} onChange={set('followup_days')} /> days
      </label>
      <label className="field">
        <span>Follow-up when they have <b>not</b> replied</span>
        <textarea rows={7} value={f.nudge_template} onChange={set('nudge_template')} />
      </label>
      <label className="field">
        <span>Follow-up when they <b>have</b> replied</span>
        <textarea rows={7} value={f.reply_template} onChange={set('reply_template')} />
      </label>
      <p className="hint">Placeholders: {'{name} {company} {role} {my_name}'}</p>
      <label className="field">
        <span>Keywords that mark a mail as recruiter mail (comma separated)</span>
        <textarea rows={3} value={f.keywords} onChange={set('keywords')} />
      </label>
      <p className="hint">Replies to mails you sent from here are always detected, keywords or not.</p>
      <button className="btn">Save</button>
    </form>
  );
}

const ENDED = {
  signed_in_elsewhere: 'Signed in elsewhere', idle: 'Inactive', logout: 'Logged out', password_changed: 'Password changed',
  token_reuse: 'Ended for safety', expired: 'Expired',
};

function SecurityCard() {
  const { idleMinutes, logout } = useAuth();
  const [data, setData] = useState(null);
  const [pw, setPw] = useState({ current_password: '', new_password: '', confirm: '' });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useMsg();

  const load = () => api('/api/auth/sessions').then(setData).catch((e) => setMsg('', e.message));
  useEffect(() => { load(); }, []); // eslint-disable-line

  const change = async (e) => {
    e.preventDefault();
    setMsg();
    if (pw.new_password !== pw.confirm) return setMsg('', 'The new passwords do not match.');
    setBusy(true);
    try {
      const r = await api('/api/auth/password', { method: 'POST', body: { current_password: pw.current_password, new_password: pw.new_password } });
      setPw({ current_password: '', new_password: '', confirm: '' });
      setMsg('Password changed.' + (r.ended_other_sessions ? ' Other sessions were logged out.' : ''));
      load();
    } catch (err) {
      setMsg('', err.message);
    }
    setBusy(false);
  };
  const set = (k) => (e) => setPw({ ...pw, [k]: e.target.value });

  return (
    <section className="card">
      <div className="row-between">
        <h2>Security</h2>
        <button className="btn ghost danger" onClick={() => logout('You logged out.')}>Log out</button>
      </div>
      <Alert kind="ok">{msg.ok}</Alert>
      <Alert>{msg.err}</Alert>
      <ul className="sec-facts">
        <li><b>One active session.</b> Logging in on another device or browser logs this one out.</li>
        <li><b>Auto logout</b> after {idleMinutes} minutes without activity (with a warning a minute before).</li>
        <li><b>Short-lived access token</b> kept only in memory, renewed through a secure HttpOnly cookie.</li>
        <li><b>Telegram alerts</b> for new logins, password changes and repeated failed logins (when Telegram is linked).</li>
      </ul>

      <h3 className="sub">Recent sign-ins</h3>
      {!data ? <p className="muted">Loading…</p> : (
        <table className="sessions">
          <thead><tr><th>Device</th><th>IP</th><th>Signed in</th><th>Status</th></tr></thead>
          <tbody>
            {data.sessions.map((s) => (
              <tr key={s.id}>
                <td>{s.browser}{s.current && <span className="pill">This device</span>}</td>
                <td className="mono">{s.ip}</td>
                <td title={fmtDate(s.created_at)}>{timeAgo(s.created_at)}</td>
                <td>{s.active ? <span className="badge st-replied">Active</span>
                  : <span className="muted">{ENDED[s.ended_reason] || 'Ended'}{s.ended_at ? ' · ' + timeAgo(s.ended_at) : ''}</span>}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      <p className="hint">Don't recognise a sign-in? Change your password: it logs out every other session.</p>

      <h3 className="sub">Change password</h3>
      <form onSubmit={change} className="pw-form">
        <label className="field">
          <span>Current password</span>
          <input type="password" value={pw.current_password} onChange={set('current_password')} required autoComplete="current-password" />
        </label>
        <label className="field">
          <span>New password</span>
          <input type="password" value={pw.new_password} onChange={set('new_password')} required minLength={8} maxLength={72} autoComplete="new-password" />
        </label>
        <label className="field">
          <span>Repeat new password</span>
          <input type="password" value={pw.confirm} onChange={set('confirm')} required minLength={8} maxLength={72} autoComplete="new-password" />
        </label>
        <p className="hint">At least 8 characters, with a letter and a number{data?.password_changed_at ? ` · last changed ${timeAgo(data.password_changed_at)}` : ''}.</p>
        <button className="btn" disabled={busy}>{busy ? 'Saving…' : 'Change password'}</button>
      </form>
    </section>
  );
}

function ResumeCard() {
  const { user, setUser } = useAuth();
  const p = user.profile;
  const [saved, setSaved] = useState(null);
  const [busy, setBusy] = useState('');
  const [msg, setMsg] = useMsg();
  const [edit, setEdit] = useState(null);

  useEffect(() => { savedResume(user.id).then(setSaved); }, [user.id]);
  useEffect(() => {
    setEdit(p ? { headline: p.headline, summary: p.summary, skills: p.skills.join(', '), target_roles: p.target_roles.join(', '), notes: p.notes || '' } : null);
  }, [p]);

  const scan = async (file) => {
    setBusy('scan');
    setMsg();
    try {
      const form = new FormData();
      form.append('resume', file);
      const r = await api('/api/profile/resume', { method: 'POST', form });
      setUser(r.user);
      setMsg('Resume scanned. Gemini will use this profile in every draft.');
    } catch (e) {
      setMsg('', e.message);
    }
    setBusy('');
  };
  const chooseAndScan = async () => {
    setMsg();
    try {
      const file = await pickResume(user.id); // also remembered for Compose
      if (!file) return;
      setSaved(await savedResume(user.id));
      await scan(file);
    } catch (e) {
      setMsg('', e.message);
    }
  };
  const scanSaved = async () => {
    try {
      await scan(await loadResume(user.id));
    } catch (e) {
      setMsg('', e.message);
    }
  };
  const save = async (e) => {
    e.preventDefault();
    setBusy('save');
    setMsg();
    try {
      const r = await api('/api/profile', { method: 'PUT', body: edit });
      setUser(r.user);
      setMsg('Profile saved.');
    } catch (err) {
      setMsg('', err.message);
    }
    setBusy('');
  };
  const remove = async () => {
    const r = await api('/api/profile', { method: 'DELETE' });
    setUser(r.user);
    setMsg('Profile deleted.');
  };
  const set = (k) => (e) => setEdit({ ...edit, [k]: e.target.value });

  return (
    <section className="card">
      <div className="row-between">
        <h2>📄 Resume profile</h2>
        {p && <span className="badge st-replied">Used in drafts</span>}
      </div>
      <Alert kind="ok">{msg.ok}</Alert>
      <Alert>{msg.err}</Alert>
      <p>
        Gemini reads your resume once and keeps a short profile: skills, experience, education, projects. That profile goes into every
        draft (follow-ups, replies, new mails), so they mention <b>your</b> real background. The file itself is not stored on the server.
      </p>
      {!user.ai.connected ? (
        <p className="hint">Connect Gemini above first: the resume is read by Gemini.</p>
      ) : (
        <div className="row">
          <button className="btn" onClick={chooseAndScan} disabled={!!busy}>{busy === 'scan' ? 'Reading your resume…' : p ? 'Choose & rescan' : 'Choose & scan resume'}</button>
          {saved && <button className="btn ghost" onClick={scanSaved} disabled={!!busy}>Scan saved “{saved.name}”</button>}
          {p && <button className="btn ghost danger" onClick={remove} disabled={!!busy}>Delete profile</button>}
        </div>
      )}

      {p && edit && (
        <form onSubmit={save} className="profile">
          <p className="hint">From <b>{p.source_file}</b>, {timeAgo(p.scanned_at)} with {p.model}. Fix anything Gemini got wrong:</p>
          <div className="kv profile-kv">
            <dt>Name</dt><dd>{p.full_name || '—'}</dd>
            {p.location && <><dt>Location</dt><dd>{p.location}</dd></>}
            {p.years_experience > 0 && <><dt>Experience</dt><dd>{p.years_experience} years</dd></>}
            {p.links?.length > 0 && <><dt>Links</dt><dd className="links">{p.links.map((l, i) => (
              <a key={i} href={/^https?:\/\//.test(l.url) ? l.url : 'https://' + l.url} target="_blank" rel="noreferrer">{l.label}</a>))}</dd></>}
          </div>
          <label className="field"><span>Headline</span><input value={edit.headline} onChange={set('headline')} maxLength={200} /></label>
          <label className="field"><span>Summary</span><textarea rows={3} value={edit.summary} onChange={set('summary')} maxLength={800} /></label>
          <label className="field"><span>Skills (comma separated — remove anything that isn't yours)</span><textarea rows={3} value={edit.skills} onChange={set('skills')} /></label>
          <label className="field"><span>Target roles</span><input value={edit.target_roles} onChange={set('target_roles')} /></label>
          {p.projects?.length > 0 && (
            <div className="field"><span>Projects ({p.projects.length})</span>
              <div className="projects">{p.projects.map((e, i) => (
                <div className="project" key={i}>
                  <div className="row-between"><b>{e.name}</b>
                    {e.links?.[0] && <a href={/^https?:\/\//.test(e.links[0]) ? e.links[0] : 'https://' + e.links[0]} target="_blank" rel="noreferrer" className="hint">repo ↗</a>}</div>
                  <p>{e.summary}</p>
                  {e.stack?.length > 0 && <div className="chips">{e.stack.map((t) => <span key={t} className="chip static">{t}</span>)}</div>}
                  {e.metrics?.length > 0 && <ul className="plain metrics">{e.metrics.map((m, j) => <li key={j}><b>{m.value}</b> {m.context}</li>)}</ul>}
                  {e.relevance && <p className="hint">{e.relevance}</p>}
                </div>
              ))}</div>
            </div>
          )}
          {p.experience?.length > 0 && (
            <div className="field"><span>Experience</span>
              <ul className="plain">{p.experience.map((e, i) => (
                <li key={i}><b>{e.role}</b> · {e.organization} {e.period && <span className="muted">{e.period}</span>}
                  {e.highlights?.length > 0 && <ul>{e.highlights.map((h, j) => <li key={j}>{h}</li>)}</ul>}</li>
              ))}</ul>
            </div>
          )}
          {p.education?.length > 0 && (
            <div className="field"><span>Education</span>
              <ul className="plain">{p.education.map((e, i) => (
                <li key={i}>{[e.degree, e.institution].filter(Boolean).join(' — ')} {e.score && <b>· {e.score}</b>} {e.period && <span className="muted">· {e.period}</span>}</li>))}</ul>
            </div>
          )}
          {(p.achievements?.length > 0 || p.certifications?.length > 0) && (
            <div className="field"><span>Achievements & certifications</span>
              <ul className="plain">{[...(p.achievements || []), ...(p.certifications || [])].map((x, i) => <li key={i}>{x}</li>)}</ul>
            </div>
          )}
          <label className="field">
            <span>Notes for Gemini</span>
            <textarea rows={2} value={edit.notes} onChange={set('notes')} maxLength={1500}
              placeholder="e.g. Available from June 2027 · open to relocation to Bangalore · prefer frontend roles" />
            <small className="hint">Added to every draft prompt along with the profile.</small>
          </label>
          <button className="btn" disabled={!!busy}>{busy === 'save' ? 'Saving…' : 'Save profile'}</button>
        </form>
      )}
    </section>
  );
}
