'use client';

import Link from 'next/link';
import { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Bell, LogOut, Trash2 } from 'lucide-react';
import { sessionApi } from '@/lib/api/client';
import { ApiError, describeError } from '@/lib/api/errors';
import type { Alert, AppNotification, SavedTrain, SessionUser } from '@/lib/api/types';
import { formatLocalTime } from '@/lib/format';
import { Banner } from '@/components/ui/Banner';
import { ListSkeleton } from '@/components/ui/Skeleton';
import { StateMessage } from '@/components/ui/StateMessage';
import { TrainCard } from '@/components/trains/TrainCard';
import { AuthForm } from './AuthForm';
import { DeleteAccount } from './DeleteAccount';
import { PushToggle } from './PushToggle';

export function MyTrains() {
  const [user, setUser] = useState<SessionUser | null | undefined>(undefined);
  const [saved, setSaved] = useState<SavedTrain[]>([]);
  const [alerts, setAlerts] = useState<Alert[]>([]);
  const [notifications, setNotifications] = useState<AppNotification[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const loadData = useCallback(async () => {
    try {
      const [s, a, n] = await Promise.all([
        sessionApi.get<{ data: SavedTrain[] }>('/me/saved-trains'),
        sessionApi.get<{ data: Alert[] }>('/me/alerts'),
        sessionApi.get<{ data: AppNotification[] }>('/me/notifications'),
      ]);
      setSaved(s.data.data);
      setAlerts(a.data.data);
      setNotifications(n.data.data);
    } catch (e) {
      setError(describeError(e));
    }
  }, []);

  const signedIn = useCallback(
    (u: SessionUser) => {
      setUser(u);
      void loadData();
    },
    [loadData],
  );

  useEffect(() => {
    sessionApi
      .get<{ data: SessionUser }>('/auth/me')
      .then((r) => signedIn(r.data.data))
      .catch((e) => {
        setUser(null);
        if (!(e instanceof ApiError && e.status === 401)) setError(describeError(e));
      });
  }, [signedIn]);

  const createAlert = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    setFormError(null);
    const form = e.currentTarget;
    const data = Object.fromEntries(new FormData(form).entries()) as Record<string, string>;
    const payload =
      data.alert_type === 'delay_exceeds'
        ? { train_number: data.train_number, alert_type: data.alert_type, threshold_minutes: Number(data.threshold_minutes) }
        : data.alert_type === 'approaching_station'
          ? { train_number: data.train_number, alert_type: data.alert_type, station_code: data.station_code }
          : { train_number: data.train_number, alert_type: data.alert_type };
    try {
      await sessionApi.post('/me/alerts', payload);
      form.reset();
      await loadData();
    } catch (err) {
      const details = err instanceof ApiError ? err.details : undefined;
      setFormError(details ? Object.values(details).flat()[0] : describeError(err));
    }
  };

  const [alertType, setAlertType] = useState('delay_exceeds');

  if (user === undefined) return <ListSkeleton rows={3} />;
  if (user === null) {
    return (
      <>
        {notice && <Banner tone="info">{notice}</Banner>}
        {error && <Banner tone="warn">{error}</Banner>}
        <AuthForm onAuthenticated={signedIn} />
      </>
    );
  }

  return (
    <div className="row g-4">
      <div className="col-lg-7">
        <div className="d-flex justify-content-between align-items-center mb-3">
          <h2 className="h5 mb-0">Saved trains</h2>
          <button
            type="button"
            className="btn btn-sm btn-rv-ghost d-inline-flex gap-2 align-items-center"
            onClick={async () => {
              await axios.post('/api/session/logout').catch(() => undefined);
              setUser(null);
            }}
          >
            <LogOut size={14} /> Sign out
          </button>
        </div>
        {error && <Banner tone="warn">{error}</Banner>}
        {saved.length === 0 ? (
          <StateMessage title="No saved trains yet" description={<>Open any train and choose “Save train”. <Link href="/trains">Search trains</Link></>} />
        ) : (
          <div className="d-flex flex-column gap-2">
            {saved.map((s) => (
              <TrainCard key={s.id} train={s.train} />
            ))}
          </div>
        )}

        <h2 className="h5 mt-4 mb-3">Notifications</h2>
        {notifications.length === 0 ? (
          <p className="small text-muted-rv">No notifications. Alerts fire only from provider-reported or estimated data, never from timetable projections.</p>
        ) : (
          <ul className="list-unstyled d-flex flex-column gap-2">
            {notifications.map((n) => (
              <li key={n.id} className="rv-card rv-card-tight small">
                <div>{n.data.message}</div>
                <div className="text-faint">
                  {formatLocalTime(n.created_at, true)} IST · source: {n.data.location_type}
                </div>
              </li>
            ))}
          </ul>
        )}
      </div>

      <div className="col-lg-5">
        <section className="rv-card">
          <h2 className="h5 d-flex align-items-center gap-2">
            <Bell size={17} aria-hidden /> Journey alerts
          </h2>
          <Banner tone="info">
            Alerts fire only when a live provider reports data for the train. Without a connected provider they are saved but stay
            silent.
          </Banner>
          <form onSubmit={createAlert} className="mt-3">
            <div className="mb-2">
              <label htmlFor="alert-train" className="form-label small text-muted-rv">
                Train number
              </label>
              <input id="alert-train" name="train_number" className="form-control" required pattern="[0-9A-Za-z]{4,6}" />
            </div>
            <div className="mb-2">
              <label htmlFor="alert-type" className="form-label small text-muted-rv">
                Notify me when
              </label>
              <select id="alert-type" name="alert_type" className="form-select" value={alertType} onChange={(e) => setAlertType(e.target.value)}>
                <option value="delay_exceeds">Delay exceeds a threshold</option>
                <option value="approaching_station">Train approaches a station</option>
                <option value="cancelled">Train is reported cancelled</option>
              </select>
            </div>
            {alertType === 'cancelled' ? null : alertType === 'delay_exceeds' ? (
              <div className="mb-3">
                <label htmlFor="alert-threshold" className="form-label small text-muted-rv">
                  Threshold (minutes)
                </label>
                <input id="alert-threshold" name="threshold_minutes" type="number" min={5} max={720} defaultValue={30} className="form-control" required />
              </div>
            ) : (
              <div className="mb-3">
                <label htmlFor="alert-station" className="form-label small text-muted-rv">
                  Station code
                </label>
                <input id="alert-station" name="station_code" className="form-control text-uppercase" maxLength={8} required />
              </div>
            )}
            {formError && <div className="alert alert-danger py-2 small">{formError}</div>}
            <button type="submit" className="btn btn-rv w-100">
              Add alert
            </button>
          </form>

          {alerts.length > 0 && (
            <ul className="list-unstyled mt-4 mb-0 d-flex flex-column gap-2">
              {alerts.map((a) => (
                <li key={a.id} className="d-flex justify-content-between align-items-center gap-2 small rv-divider pt-2">
                  <span>
                    <span className="rv-mono text-info">{a.train.train_number}</span>{' '}
                    {a.alert_type === 'delay_exceeds'
                      ? `delay ≥ ${a.threshold_minutes} min`
                      : a.alert_type === 'cancelled'
                        ? 'reported cancelled'
                        : `approaching ${a.station?.code}`}
                  </span>
                  <button
                    type="button"
                    className="btn btn-sm btn-rv-ghost"
                    aria-label={`Delete alert for ${a.train.train_number}`}
                    onClick={async () => {
                      await sessionApi.delete(`/me/alerts/${a.id}`).catch(() => undefined);
                      await loadData();
                    }}
                  >
                    <Trash2 size={14} />
                  </button>
                </li>
              ))}
            </ul>
          )}

          <PushToggle />
        </section>

        <div className="mt-4">
          <DeleteAccount
            onDeleted={() => {
              setUser(null);
              setSaved([]);
              setAlerts([]);
              setNotifications([]);
              setError(null);
              setNotice('Your account and everything linked to it have been deleted.');
            }}
          />
        </div>
      </div>
    </div>
  );
}
