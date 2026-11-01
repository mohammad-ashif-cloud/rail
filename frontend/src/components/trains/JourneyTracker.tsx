'use client';

import Link from 'next/link';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { RefreshCw } from 'lucide-react';
import { api } from '@/lib/api/client';
import { describeError } from '@/lib/api/errors';
import type { LiveStatus, TrainStop } from '@/lib/api/types';
import { formatDelay, formatLocalTime, RUNNING_STATUS_LABELS, todayInIndia } from '@/lib/format';
import { Banner } from '@/components/ui/Banner';
import { DemoBadge, FreshnessBadge, LocationBadge } from '@/components/ui/Badges';
import { Skeleton } from '@/components/ui/Skeleton';

const POLL_MS = 60_000;

function shiftDate(iso: string, days: number): string {
  const d = new Date(`${iso}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

/**
 * Journey status + station timeline. Polls the live endpoint; every value shows where it came from.
 */
export function JourneyTracker({ trainNumber, stops, maxDay }: { trainNumber: string; stops: TrainStop[]; maxDay: number }) {
  const today = useMemo(() => todayInIndia(), []);
  const dates = useMemo(
    () => Array.from({ length: Math.min(3, Math.max(1, maxDay)) }, (_, i) => shiftDate(today, -i)),
    [today, maxDay],
  );
  const [date, setDate] = useState(today);
  const [live, setLive] = useState<LiveStatus | null>(null);
  const [error, setError] = useState<string | null>(null);
  // Loading = the data on screen is not for the selected date yet.
  const [loadedDate, setLoadedDate] = useState<string | null>(null);
  const loading = loadedDate !== date;
  const [showAll, setShowAll] = useState(false);

  const load = useCallback(
    (signal?: AbortSignal) =>
      api
        .get<{ data: LiveStatus }>(`/trains/${trainNumber}/live`, { params: { date }, signal })
        .then((r) => {
          setLive(r.data.data);
          setError(null);
        })
        .catch((e) => {
          if (!signal?.aborted) setError(describeError(e));
        })
        .finally(() => {
          if (!signal?.aborted) setLoadedDate(date);
        }),
    [trainNumber, date],
  );

  useEffect(() => {
    const controller = new AbortController();
    void load(controller.signal);
    const id = setInterval(() => document.visibilityState === 'visible' && void load(controller.signal), POLL_MS);
    return () => {
      controller.abort();
      clearInterval(id);
    };
  }, [load]);

  const lastCode = live?.last_station?.code ?? null;
  const lastIndex = lastCode ? stops.findIndex((s) => s.station?.code === lastCode) : -1;
  const visible = showAll ? stops : stops.filter((s) => s.is_halt);
  const passThrough = stops.length - stops.filter((s) => s.is_halt).length;

  return (
    <div className="d-flex flex-column gap-3">
      <section className="rv-card" aria-label="Journey status" aria-live="polite">
        <div className="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
          <h2 className="h5 mb-0">Journey status</h2>
          <div className="d-flex gap-2 align-items-center">
            <label htmlFor="journey-date" className="visually-hidden">
              Journey start date
            </label>
            <select id="journey-date" className="form-select form-select-sm" value={date} onChange={(e) => setDate(e.target.value)}>
              {dates.map((d, i) => (
                <option key={d} value={d}>
                  {i === 0 ? `Started today (${d})` : `Started ${d}`}
                </option>
              ))}
            </select>
            <button type="button" className="btn btn-sm btn-rv-ghost" onClick={() => void load()} aria-label="Refresh status">
              <RefreshCw size={14} />
            </button>
          </div>
        </div>

        {loading ? (
          <div className="d-flex flex-column gap-2">
            <Skeleton height={18} width="50%" />
            <Skeleton height={14} />
            <Skeleton height={14} width="80%" />
          </div>
        ) : error ? (
          <Banner tone="warn">{error}</Banner>
        ) : live ? (
          <>
            <div className="d-flex flex-wrap gap-2 mb-3">
              <LocationBadge type={live.location.type} />
              <FreshnessBadge freshness={live.freshness} />
              {live.provider?.is_demo && <DemoBadge />}
              <span className="rv-chip">{RUNNING_STATUS_LABELS[live.running_status]}</span>
            </div>
            <div className="row g-3 mb-3">
              <div className="col-6 col-md-3">
                <div className="rv-stat-label">Delay</div>
                <div className="fw-semibold">{formatDelay(live.delay_minutes)}</div>
              </div>
              <div className="col-6 col-md-3">
                <div className="rv-stat-label">Speed</div>
                <div className="fw-semibold">{live.speed_kmh !== null ? `${live.speed_kmh} km/h` : 'Not reported'}</div>
              </div>
              <div className="col-6 col-md-3">
                <div className="rv-stat-label">Last point</div>
                <div className="fw-semibold text-truncate">{live.last_station?.name ?? '—'}</div>
              </div>
              <div className="col-6 col-md-3">
                <div className="rv-stat-label">Next point</div>
                <div className="fw-semibold text-truncate">{live.next_station?.name ?? '—'}</div>
                {live.next_station && (
                  <div className="small text-muted-rv">
                    {live.next_station.schedule_source === 'open_dataset' ? 'Historical timetable' : 'Scheduled'}{' '}
                    {formatLocalTime(live.next_station.scheduled_arrival)}
                    {live.next_station.expected_arrival && <> · expected {formatLocalTime(live.next_station.expected_arrival)}</>}
                  </div>
                )}
              </div>
            </div>
            {live.progress_percent !== null && (
              <div className="mb-3">
                <div className="d-flex justify-content-between small text-faint mb-1">
                  <span>Timetable progress</span>
                  <span className="rv-mono">{Math.round(live.progress_percent)}%</span>
                </div>
                <div className="rv-progress" role="progressbar" aria-valuenow={live.progress_percent} aria-valuemin={0} aria-valuemax={100}>
                  <span style={{ width: `${live.progress_percent}%` }} />
                </div>
              </div>
            )}
            <dl className="small mb-0 text-muted-rv">
              <div>
                <dt className="d-inline fw-normal text-faint">Source: </dt>
                <dd className="d-inline">{live.provider ? live.provider.name : 'Timetable (no live provider data)'}</dd>
              </div>
              <div>
                <dt className="d-inline fw-normal text-faint">Last reported: </dt>
                <dd className="d-inline">{live.last_reported_at ? `${formatLocalTime(live.last_reported_at, true)} IST` : 'Not applicable'}</dd>
              </div>
            </dl>
            {live.notes.length > 0 && (
              <ul className="small text-faint mt-2 mb-0 ps-3">
                {live.notes.map((n) => (
                  <li key={n}>{n}</li>
                ))}
              </ul>
            )}
          </>
        ) : null}
      </section>

      <section className="rv-card" aria-label="Route timeline">
        <div className="d-flex justify-content-between align-items-center mb-2 gap-2 flex-wrap">
          <h2 className="h5 mb-0">Stations</h2>
          {passThrough > 0 && (
            <button type="button" className="btn btn-sm btn-rv-ghost" onClick={() => setShowAll((v) => !v)} aria-pressed={showAll}>
              {showAll ? 'Show halts only' : `Show ${passThrough} pass-through points`}
            </button>
          )}
        </div>
        <ol className="rv-timeline">
          {visible.map((stop) => {
            const index = stops.indexOf(stop);
            const state = lastIndex < 0 ? 'future' : index < lastIndex ? 'passed' : index === lastIndex ? 'current' : 'future';
            const major = index === 0 || index === stops.length - 1;
            return (
              <li key={stop.sequence} data-state={state} data-major={major}>
                <span className="rv-node" aria-hidden />
                <div className="min-w-0">
                  {stop.station ? (
                    <Link href={`/stations/${stop.station.code}`} className={`text-decoration-none ${stop.is_halt ? 'text-body fw-medium' : 'text-muted-rv'}`}>
                      {stop.station.name}
                    </Link>
                  ) : (
                    '—'
                  )}
                  <div className="small text-faint">
                    <span className="rv-mono">{stop.station?.code}</span>
                    {stop.is_halt ? (stop.halt_minutes ? ` · halt ${stop.halt_minutes} min` : '') : ' · passes without halt'}
                    {stop.day > 1 && ` · day ${stop.day}`}
                  </div>
                </div>
                <div className="text-end rv-mono small">
                  <div>{stop.arrival_time ?? <span className="text-faint">start</span>}</div>
                  <div className="text-muted-rv">{stop.departure_time ?? <span className="text-faint">end</span>}</div>
                </div>
              </li>
            );
          })}
        </ol>
        <p className="small text-faint mt-2 mb-0">Scheduled times are Indian Standard Time (IST), from the open timetable dataset.</p>
      </section>
    </div>
  );
}
