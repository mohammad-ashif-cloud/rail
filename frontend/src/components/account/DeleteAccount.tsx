'use client';

import { useState } from 'react';
import axios from 'axios';
import { UserX } from 'lucide-react';
import { describeError } from '@/lib/api/errors';
import { disablePush } from '@/lib/push';

/**
 * Permanently deletes the account and everything linked to it on the server (saved trains, alerts, notifications,
 * push subscriptions, sign-ins). Journeys saved for offline use live on the device and are not affected.
 */
export function DeleteAccount({ onDeleted }: { onDeleted: () => void }) {
  const [open, setOpen] = useState(false);
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await axios.post('/api/session/delete-account', { password }, { headers: { Accept: 'application/json' } });
    } catch (err) {
      const body = axios.isAxiosError(err) ? (err.response?.data as { error?: { message?: string; details?: Record<string, string[]> } } | undefined) : undefined;
      const details = body?.error?.details;
      setError(details ? Object.values(details).flat()[0] : (body?.error?.message ?? describeError(err)));
      setBusy(false);
      return;
    }
    // The server already forgot this browser's push address; stop the browser from keeping it too.
    await disablePush().catch(() => undefined);
    onDeleted();
  };

  if (!open) {
    return (
      <button type="button" className="btn btn-sm btn-rv-ghost d-inline-flex gap-2 align-items-center" onClick={() => setOpen(true)}>
        <UserX size={14} aria-hidden /> Delete my account
      </button>
    );
  }

  return (
    <form onSubmit={submit} className="rv-card" aria-label="Delete my account">
      <h2 className="h6">Delete my account</h2>
      <p className="small text-muted-rv">
        This permanently deletes your account, saved trains, alerts, notifications and notification settings. It cannot be undone. Journeys saved for
        offline use stay on this device until you remove them on the On-board page.
      </p>
      <label htmlFor="delete-password" className="form-label small text-muted-rv">
        Enter your password to confirm
      </label>
      <input
        id="delete-password"
        type="password"
        autoComplete="current-password"
        className="form-control mb-2"
        required
        value={password}
        onChange={(e) => setPassword(e.target.value)}
      />
      {error && <div className="alert alert-danger py-2 small">{error}</div>}
      <div className="d-flex gap-2">
        <button type="submit" className="btn btn-sm btn-danger" disabled={busy || password === ''}>
          {busy ? 'Deleting…' : 'Delete permanently'}
        </button>
        <button
          type="button"
          className="btn btn-sm btn-rv-ghost"
          disabled={busy}
          onClick={() => {
            setOpen(false);
            setPassword('');
            setError(null);
          }}
        >
          Cancel
        </button>
      </div>
    </form>
  );
}
