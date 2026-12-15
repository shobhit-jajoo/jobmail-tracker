import { useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../auth';
import { Alert } from '../components/ui';

export default function AuthPage({ mode }) {
  const isLogin = mode === 'login';
  const { login, register, notice, setNotice } = useAuth();
  const [form, setForm] = useState({ name: '', email: '', password: '' });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value });

  const submit = async (e) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    setNotice('');
    try {
      if (isLogin) await login(form.email, form.password);
      else await register(form.name, form.email, form.password);
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };

  return (
    <div className="auth">
      <section className="auth-pitch">
        <div className="brand big">
          <span className="brand-mark" aria-hidden>✉</span>
          <div className="brand-name">JobMail</div>
        </div>
        <h1>
          Send the mail.<br />
          <em>Never miss the reply.</em>
        </h1>
        <ol className="steps">
          <li><span><b>Write to recruiters</b> from your own Gmail, right here.</span></li>
          <li><span><b>We watch your inbox</b> for their replies and any hiring mail.</span></li>
          <li><span><b>Telegram pings you</b> with the details and a one-tap follow-up link.</span></li>
        </ol>
      </section>
      <section className="auth-card-wrap">
        <form className="card auth-card" onSubmit={submit}>
          <h2>{isLogin ? 'Welcome back' : 'Create your account'}</h2>
          {notice && !error && <Alert kind="ok">{notice}</Alert>}
          <Alert>{error}</Alert>
          {!isLogin && (
            <label className="field">
              <span>Your name</span>
              <input value={form.name} onChange={set('name')} required autoComplete="name" />
            </label>
          )}
          <label className="field">
            <span>Email</span>
            <input type="email" value={form.email} onChange={set('email')} required autoComplete="email" />
          </label>
          <label className="field">
            <span>Password</span>
            <input type="password" value={form.password} onChange={set('password')} required minLength={isLogin ? 1 : 8} maxLength={72}
              autoComplete={isLogin ? 'current-password' : 'new-password'} />
            {!isLogin && <small className="hint">At least 8 characters, with a letter and a number.</small>}
          </label>
          <button className="btn wide" disabled={busy}>{busy ? 'Please wait…' : isLogin ? 'Log in' : 'Sign up'}</button>
          <p className="muted center">
            {isLogin ? <>New here? <Link to="/register">Create an account</Link></> : <>Have an account? <Link to="/login">Log in</Link></>}
          </p>
        </form>
      </section>
    </div>
  );
}
