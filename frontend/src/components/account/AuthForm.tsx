'use client';

import { useState } from 'react';
import axios from 'axios';
import type { SessionUser } from '@/lib/api/types';

export function AuthForm({ onAuthenticated }: { onAuthenticated: (user: SessionUser) => void }) {
  const [mode, setMode] = useState<'login' | 'register'>('login');
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);

  const submit = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    setFieldErrors({});
    const form = Object.fromEntries(new FormData(e.currentTarget).entries());
    try {
      const r = await axios.post<{ data: { user: SessionUser } }>(`/api/session/${mode}`, form);
      onAuthenticated(r.data.data.user);
    } catch (err) {
      const body = axios.isAxiosError(err) ? err.response?.data?.error : null;
      setError(body?.message ?? 'Could not reach the server. Please try again.');
      setFieldErrors(body?.details ?? {});
    } finally {
      setBusy(false);
    }
  };

  const field = (name: string, label: string, type: string, autoComplete: string, extra: React.InputHTMLAttributes<HTMLInputElement> = {}) => (
    <div className="mb-3">
      <label htmlFor={`auth-${name}`} className="form-label small text-muted-rv">
        {label}
      </label>
      <input
        id={`auth-${name}`}
        name={name}
        type={type}
        autoComplete={autoComplete}
        className={`form-control ${fieldErrors[name] ? 'is-invalid' : ''}`}
        aria-describedby={fieldErrors[name] ? `auth-${name}-error` : undefined}
        required
        {...extra}
      />
      {fieldErrors[name] && (
        <div id={`auth-${name}-error`} className="invalid-feedback">
          {fieldErrors[name][0]}
        </div>
      )}
    </div>
  );

  return (
    <div className="rv-card mx-auto" style={{ maxWidth: 440 }}>
      <div className="btn-group w-100 mb-4" role="tablist">
        {(['login', 'register'] as const).map((m) => (
          <button
            key={m}
            type="button"
            role="tab"
            aria-selected={mode === m}
            className={`btn ${mode === m ? 'btn-rv' : 'btn-rv-ghost'}`}
            onClick={() => setMode(m)}
          >
            {m === 'login' ? 'Sign in' : 'Create account'}
          </button>
        ))}
      </div>
      <form onSubmit={submit} noValidate>
        {mode === 'register' && field('name', 'Name', 'text', 'name', { maxLength: 80 })}
        {field('email', 'Email', 'email', 'email', { maxLength: 190 })}
        {field('password', 'Password', 'password', mode === 'login' ? 'current-password' : 'new-password', {
          minLength: mode === 'register' ? 10 : undefined,
        })}
        {mode === 'register' && <p className="small text-faint">At least 10 characters, including letters and numbers.</p>}
        {mode === 'register' && (
          <div className="form-check mb-3">
            <input
              id="auth-adult"
              name="adult"
              type="checkbox"
              className={`form-check-input ${fieldErrors.adult ? 'is-invalid' : ''}`}
              aria-describedby={fieldErrors.adult ? 'auth-adult-error' : undefined}
              required
            />
            <label htmlFor="auth-adult" className="form-check-label small">
              I am 18 or older
            </label>
            {fieldErrors.adult && (
              <div id="auth-adult-error" className="invalid-feedback">
                {fieldErrors.adult[0]}
              </div>
            )}
            <div className="small text-faint">Accounts are for adults. You can use RailVerse without an account at any age.</div>
          </div>
        )}
        {error && (
          <div className="alert alert-danger py-2 small" role="alert">
            {error}
          </div>
        )}
        <button type="submit" className="btn btn-rv w-100" disabled={busy}>
          {busy ? 'Please wait…' : mode === 'login' ? 'Sign in' : 'Create account'}
        </button>
      </form>
    </div>
  );
}
