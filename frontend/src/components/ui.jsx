import { useCallback, useEffect, useState } from 'react';
import { api } from '../api';
import { useAuth } from '../auth';

const STATUS = {
  sent: { label: 'Awaiting reply', cls: 'st-sent' },
  followed_up: { label: 'Followed up', cls: 'st-follow' },
  replied: { label: 'Replied', cls: 'st-replied' },
};

export const CATEGORY = {
  interview: '🗓 Interview',
  offer: '🎉 Offer',
  assessment: '📝 Assessment',
  application_update: '📄 Update',
  rejection: '🙁 Rejection',
  recruiter_outreach: '🤝 Outreach',
  auto_reply: '🤖 Auto-reply',
  other_job: '💼 Job related',
  not_job: '🗑 Not job related',
};

export function StatusBadge({ status }) {
  const s = STATUS[status] || { label: status, cls: '' };
  return <span className={'badge ' + s.cls}>{s.label}</span>;
}

/** Gemini's verdict on an incoming mail (category, summary, reason). */
export function AiNote({ ai, compact }) {
  if (!ai) return null;
  if (ai.error) return <div className="ai-note err small">Gemini could not check this mail: {ai.error}</div>;
  if (compact) return <span className="pill pill-ai">{CATEGORY[ai.category] || ai.category}</span>;
  return (
    <div className="ai-note">
      <div className="row">
        <span className="pill pill-ai">✨ {CATEGORY[ai.category] || ai.category}</span>
        <span className="muted small">{Math.round((ai.confidence ?? 0) * 100)}% sure · {ai.follow_up_needed ? 'reply expected' : 'no reply needed'}</span>
      </div>
      {ai.summary && <p>{ai.summary}</p>}
      {ai.reason && <p className="muted small">Why: {ai.reason}</p>}
    </div>
  );
}

export function Alert({ kind = 'error', children, onClose }) {
  if (!children) return null;
  return (
    <div className={'alert alert-' + kind} role={kind === 'error' ? 'alert' : 'status'}>
      <span>{children}</span>
      {onClose && <button className="link-btn" onClick={onClose} aria-label="Dismiss">×</button>}
    </div>
  );
}

export function Empty({ title, children }) {
  return (
    <div className="empty">
      <div className="empty-title">{title}</div>
      <div className="muted">{children}</div>
    </div>
  );
}

/**
 * Loads the follow-up draft (GET {base}/followup, written by Gemini when smart mode is on),
 * lets the user edit or regenerate it with extra instructions, then POSTs it.
 * base = /api/emails/{id} or /api/inbox/{id}
 */
export function FollowUpDialog({ base, onClose, onSent }) {
  const [draft, setDraft] = useState(null);
  const [body, setBody] = useState('');
  const [hint, setHint] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [sending, setSending] = useState(false);

  const load = useCallback(async (opts = {}) => {
    setLoading(true);
    setError('');
    const p = new URLSearchParams();
    if (opts.fresh) p.set('fresh', '1');
    if (opts.hint) p.set('hint', opts.hint);
    try {
      const d = await api(`${base}/followup?${p}`);
      setDraft(d);
      setBody(d.body);
    } catch (e) {
      setError(e.message);
    }
    setLoading(false);
  }, [base]);

  useEffect(() => { load(); }, [load]);

  useEffect(() => {
    const onKey = (e) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  const send = async () => {
    setSending(true);
    setError('');
    try {
      const r = await api(base + '/followup', { method: 'POST', body: { body } });
      onSent?.(r);
      onClose();
    } catch (e) {
      setError(e.message);
      setSending(false);
    }
  };

  const { user } = useAuth();
  const smart = user?.ai?.connected && user?.ai?.enabled;
  const ai = draft?.source === 'gemini';
  return (
    <div className="modal-back" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div className="modal" role="dialog" aria-modal="true" aria-labelledby="fu-title">
        <div className="row-between">
          <h2 id="fu-title">Send follow-up</h2>
          {draft && <span className={'pill ' + (ai ? 'pill-ai' : '')}>{ai ? '✨ Drafted by Gemini' : 'From your template'}</span>}
        </div>
        <Alert>{error}</Alert>
        {draft?.ai_error && <Alert kind="error">Gemini failed, so your template is shown instead: {draft.ai_error}</Alert>}
        {!draft && loading && <p className="muted">Preparing draft…</p>}
        {draft && (
          <>
            <dl className="kv">
              <dt>To</dt><dd>{draft.to}</dd>
              <dt>Subject</dt><dd>{draft.subject}</dd>
            </dl>
            <label className="field">
              <span>Message</span>
              <textarea rows={11} value={body} onChange={(e) => setBody(e.target.value)} disabled={loading} />
            </label>
            {smart && <div className="row regen">
              <input className="grow" value={hint} onChange={(e) => setHint(e.target.value)}
                placeholder="Tell Gemini what to change, e.g. “say I'm free Monday after 3pm”" aria-label="Instructions for Gemini" />
              <button className="btn ghost" onClick={() => load({ fresh: true, hint })} disabled={loading}>
                {loading ? 'Writing…' : '✨ Regenerate'}
              </button>
            </div>}
            <p className="hint">Sent from your Gmail in the same thread as the original conversation. Check the text before sending.</p>
          </>
        )}
        <div className="row-end">
          <button className="btn ghost" onClick={onClose}>Cancel</button>
          <button className="btn" disabled={!draft || sending || loading || !body.trim()} onClick={send}>
            {sending ? 'Sending…' : 'Send follow-up'}
          </button>
        </div>
      </div>
    </div>
  );
}
