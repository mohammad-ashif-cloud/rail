'use client';

import { useEffect, useState } from 'react';
import { BellOff, BellRing } from 'lucide-react';
import { ApiError, describeError } from '@/lib/api/errors';
import { disablePush, enablePush, pushSupport, sendTestPush, type PushSupport } from '@/lib/push';

/** Turns push delivery of journey alerts on or off for this browser. */
export function PushToggle() {
  const [support, setSupport] = useState<PushSupport | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<{ tone: 'ok' | 'error'; text: string } | null>(null);

  const refresh = () =>
    pushSupport()
      .then(setSupport)
      .catch((e) => setSupport({ state: 'unsupported', reason: describeError(e) }));
  useEffect(() => {
    void refresh();
  }, []);

  const run = async (action: () => Promise<string>) => {
    setBusy(true);
    setMessage(null);
    try {
      setMessage({ tone: 'ok', text: await action() });
    } catch (e) {
      // Browser errors (permission refused, no worker) carry a useful message; API errors go through describeError.
      setMessage({ tone: 'error', text: e instanceof Error && !(e instanceof ApiError) ? e.message : describeError(e) });
    } finally {
      setBusy(false);
      await refresh();
    }
  };

  let body: React.ReactNode;
  if (support === null) body = <p className="small text-faint mb-0">Checking this browser…</p>;
  else if (support.state === 'unsupported') body = <p className="small text-muted-rv mb-0">{support.reason}</p>;
  else if (support.state === 'server-disabled') body = <p className="small text-muted-rv mb-0">Push notifications are not set up on this server yet. Alerts still appear below.</p>;
  else if (support.state === 'denied')
    body = <p className="small text-muted-rv mb-0">Notifications are blocked for this site. Allow them in your browser&apos;s site settings, then reload.</p>;
  else
    body = (
      <div className="d-flex flex-wrap gap-2 align-items-center">
        {support.subscribed ? (
          <>
            <button type="button" className="btn btn-sm btn-rv-ghost" disabled={busy} onClick={() => run(async () => (await disablePush(), 'Push turned off on this browser.'))}>
              <BellOff size={14} aria-hidden /> Turn off on this browser
            </button>
            <button
              type="button"
              className="btn btn-sm btn-rv-ghost"
              disabled={busy}
              onClick={() => run(async () => ((await sendTestPush()) > 0 ? 'Test notification sent.' : 'No browser received it. Turn push off and on again.'))}
            >
              Send a test
            </button>
          </>
        ) : (
          <button
            type="button"
            className="btn btn-sm btn-rv"
            disabled={busy}
            onClick={() => run(async () => (await enablePush(support.publicKey), 'Push turned on. Alerts will also arrive as notifications on this browser.'))}
          >
            <BellRing size={14} aria-hidden /> Turn on push notifications
          </button>
        )}
      </div>
    );

  return (
    <div className="rv-divider pt-3 mt-3">
      <h3 className="h6 mb-1">Push notifications</h3>
      <p className="small text-faint mb-2">Get your alerts as phone or desktop notifications, even when RailVerse is closed (needs a connection).</p>
      {body}
      {message && (
        <p className={`small mt-2 mb-0 ${message.tone === 'error' ? 'text-danger' : 'text-muted-rv'}`} role={message.tone === 'error' ? 'alert' : 'status'}>
          {message.text}
        </p>
      )}
    </div>
  );
}
