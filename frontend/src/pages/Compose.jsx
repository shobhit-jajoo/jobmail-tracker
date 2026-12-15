import { useEffect, useMemo, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api } from '../api';
import { useAuth } from '../auth';
import { Alert } from '../components/ui';
import { chooseFile, forgetResume, loadResume, MAX_BYTES, pickResume, savedResume, supportsHandles } from '../resumeStore';

const TEMPLATES = {
  'Job application': {
    subject: 'Application for the {role} role at {company}',
    body: `Hi {name},

I hope you are doing well. I came across the {role} role at {company} and I would love to be considered for it.

I have hands-on experience with web development (React, PHP, MongoDB) and I enjoy building real products end to end. I have attached my resume for your reference.

Would you be open to a short call this week to discuss whether I could be a good fit?

Thank you for your time.

Best regards,
{my_name}`,
  },
  'Internship request': {
    subject: 'Internship request – {company}',
    body: `Hi {name},

I am a student interested in the {role} internship at {company}. I have been following your team's work and would be excited to contribute and learn.

My resume is attached. I would be grateful if you could let me know about any open internship positions.

Thank you,
{my_name}`,
  },
  Referral: {
    subject: 'Referral request for the {role} role at {company}',
    body: `Hi {name},

I hope you're doing great! I noticed that {company} is hiring for the {role} role and I believe my skills match it well.

Would you be comfortable referring me, or pointing me to the right person? I have attached my resume.

Thanks a lot,
{my_name}`,
  },
  Blank: { subject: '', body: '' },
};

const fill = (text, v) =>
  text
    .replaceAll('{name}', v.recruiter_name.trim().split(' ')[0] || 'there')
    .replaceAll('{company}', v.company || 'your company')
    .replaceAll('{role}', v.role || 'open')
    .replaceAll('{my_name}', v.my_name);

export default function Compose() {
  const { user } = useAuth();
  const nav = useNavigate();
  const [tpl, setTpl] = useState('Job application');
  const [f, setF] = useState({ to: '', recruiter_name: '', company: '', role: '' });
  const [subject, setSubject] = useState(null); // null = follow template
  const [body, setBody] = useState(null);
  const [saved, setSaved] = useState(null); // resume remembered on this computer
  const [attachResume, setAttachResume] = useState(true);
  const [oneOff, setOneOff] = useState(null); // a different file, just for this mail
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [aiBusy, setAiBusy] = useState(false);
  const [hint, setHint] = useState('');

  useEffect(() => { savedResume(user.id).then(setSaved); }, [user.id]);

  const chooseResume = async () => {
    setError('');
    try {
      const file = await pickResume(user.id);
      if (file) {
        setSaved(await savedResume(user.id));
        setAttachResume(true);
      }
    } catch (e) {
      setError(e.message);
    }
  };
  const forget = async () => {
    await forgetResume(user.id);
    setSaved(null);
  };
  const pickOneOff = async () => {
    const file = await chooseFile('.pdf,.doc,.docx,.png,.jpg,.jpeg,.txt');
    if (file && file.size > MAX_BYTES) return setError('Attachments must be under 5 MB.');
    if (file) setOneOff(file);
  };

  const writeWithGemini = async () => {
    setAiBusy(true);
    setError('');
    try {
      const d = await api('/api/ai/compose', { method: 'POST', body: { ...f, kind: tpl, hint } });
      if (d.subject) setSubject(d.subject);
      setBody(d.body);
    } catch (e) {
      setError(e.message);
    }
    setAiBusy(false);
  };

  const vars = { ...f, my_name: user.name };
  const filledSubject = useMemo(() => subject ?? fill(TEMPLATES[tpl].subject, vars), [subject, tpl, f]); // eslint-disable-line
  const filledBody = useMemo(() => body ?? fill(TEMPLATES[tpl].body, vars), [body, tpl, f]); // eslint-disable-line

  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });
  const pickTemplate = (name) => {
    setTpl(name);
    setSubject(null);
    setBody(null);
  };

  const submit = async (e) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    // Read the resume first, while we are still inside the submit gesture (Chrome may ask for permission).
    let file = oneOff;
    if (!file && saved && attachResume) {
      try {
        file = await loadResume(user.id);
      } catch (err) {
        setError(err.message);
        setBusy(false);
        return;
      }
    }
    const form = new FormData();
    Object.entries(f).forEach(([k, v]) => form.append(k, v));
    form.append('subject', filledSubject);
    form.append('body', filledBody);
    if (file) form.append('attachment', file);
    try {
      const { email } = await api('/api/emails', { method: 'POST', form });
      nav(`/emails/${email.id}`, { state: { justSent: true } });
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };

  if (!user.gmail.connected) {
    return (
      <div className="page">
        <h1>Compose</h1>
        <div className="card">
          <p>Connect your Gmail first so mails go out from your own address.</p>
          <Link to="/settings" className="btn">Connect Gmail</Link>
        </div>
      </div>
    );
  }

  return (
    <div className="page">
      <header className="page-head">
        <div>
          <p className="eyebrow">From {user.gmail.address}</p>
          <h1>Write to a recruiter</h1>
        </div>
      </header>
      <form className="compose" onSubmit={submit}>
        <section className="card">
          <h2>Recruiter</h2>
          <label className="field">
            <span>Recruiter email *</span>
            <input type="email" required value={f.to} onChange={set('to')} placeholder="priya@company.com" />
          </label>
          <label className="field">
            <span>Recruiter name</span>
            <input value={f.recruiter_name} onChange={set('recruiter_name')} placeholder="Priya Sharma" />
          </label>
          <div className="two">
            <label className="field">
              <span>Company</span>
              <input value={f.company} onChange={set('company')} placeholder="Acme Corp" />
            </label>
            <label className="field">
              <span>Role</span>
              <input value={f.role} onChange={set('role')} placeholder="Frontend Developer" />
            </label>
          </div>
          <div className="field">
            <span>Template</span>
            <div className="chips">
              {Object.keys(TEMPLATES).map((t) => (
                <button type="button" key={t} className={'chip' + (t === tpl ? ' on' : '')} onClick={() => pickTemplate(t)}>{t}</button>
              ))}
            </div>
          </div>
          {user.ai.connected && (
            <div className="field ai-write">
              <span>✨ Let Gemini write it{user.profile ? ' from your resume profile' : ''}</span>
              <div className="row">
                <input className="grow" value={hint} onChange={(e) => setHint(e.target.value)}
                  placeholder="Optional: “mention my React project”, “keep it short”" aria-label="Instructions for Gemini" />
                <button type="button" className="btn ghost" onClick={writeWithGemini} disabled={aiBusy}>
                  {aiBusy ? 'Writing…' : 'Write with Gemini'}
                </button>
              </div>
              {!user.profile && <small className="hint">Tip: scan your resume in <Link to="/settings">Settings</Link> so drafts mention your real skills.</small>}
            </div>
          )}
          <div className="field">
            <span>Attachment</span>
            {oneOff ? (
              <div className="attach">
                <span>📎 <b>{oneOff.name}</b> <span className="muted">(this mail only)</span></span>
                <button type="button" className="link-btn" onClick={() => setOneOff(null)}>Remove</button>
              </div>
            ) : saved ? (
              <div className="attach">
                <label className="check">
                  <input type="checkbox" checked={attachResume} onChange={(e) => setAttachResume(e.target.checked)} />
                  <span>Attach my resume <b>{saved.name}</b></span>
                </label>
                <span className="row">
                  <button type="button" className="link-btn" onClick={chooseResume}>Change</button>
                  <button type="button" className="link-btn" onClick={forget}>Forget</button>
                </span>
              </div>
            ) : (
              <div className="attach">
                <button type="button" className="btn ghost small" onClick={chooseResume}>Choose my resume…</button>
              </div>
            )}
            <small className="hint">
              {supportsHandles
                ? 'Your resume stays on this computer: the app remembers where the file is and reads the latest version when you send.'
                : 'Your resume is remembered in this browser on this computer.'}{' '}
              Our server never stores it.{' '}
              {!oneOff && <button type="button" className="link-btn" onClick={pickOneOff}>Attach a different file once</button>}
            </small>
          </div>
        </section>

        <section className="card">
          <h2>Message</h2>
          <Alert>{error}</Alert>
          <label className="field">
            <span>Subject *</span>
            <input required value={filledSubject} onChange={(e) => setSubject(e.target.value)} />
          </label>
          <label className="field">
            <span>Body *</span>
            <textarea required rows={16} value={filledBody} onChange={(e) => setBody(e.target.value)} />
          </label>
          <div className="row-between">
            <small className="hint">Placeholders fill in from the recruiter details as you type.</small>
            <button className="btn" disabled={busy}>{busy ? 'Sending…' : 'Send mail ↗'}</button>
          </div>
        </section>
      </form>
    </div>
  );
}
