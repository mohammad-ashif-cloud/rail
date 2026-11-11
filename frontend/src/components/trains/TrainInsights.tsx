'use client';

import { useMemo, useState, type FormEvent } from 'react';
import { Armchair, Clock4, IndianRupee, TrainTrack } from 'lucide-react';
import type { CoachFormation, FareQuote, Punctuality, SeatAvailability, TrainSchedule, TrainStop } from '@/lib/api/types';
import { providerData, useProvider, type ProviderState } from '@/lib/api/useProvider';
import { formatDelay } from '@/lib/format';
import { formatInr, humanise } from '@/lib/format-money';
import { addDays, formatJourneyDate } from '@/lib/journey/dates';
import { DatePicker } from '@/components/ui/DatePicker';
import { ProviderNote } from '@/components/ui/ProviderNote';
import { Skeleton } from '@/components/ui/Skeleton';
import { CardTitle, useCardCollapse } from '@/components/ui/CollapsibleCard';

/** Common reservation classes, used when the provider lists none for this train. */
const FALLBACK_CLASSES = ['SL', '3A', '2A', '1A', 'CC', '2S', '3E', 'EC'];
const QUOTAS: { code: string; label: string }[] = [
  { code: 'GN', label: 'General' },
  { code: 'TQ', label: 'Tatkal' },
  { code: 'PT', label: 'Premium Tatkal' },
  { code: 'LD', label: 'Ladies' },
  { code: 'SS', label: 'Senior citizen / lower berth' },
];

/* Current provider data about the train: punctuality and coach position (main column), seats and fare (below). */

/** `state` comes from the journey tracker, which also uses the per-station averages for "usually arrives" times. */
export function PunctualityCard({ state }: { state: ProviderState<Punctuality> }) {
  const data = providerData(state);
  const [open, setOpen] = useState(false);
  const s = data?.summary;
  const card = useCardCollapse(false);

  return (
    <section className="rv-card" aria-label="Punctuality" {...card.cardProps}>
      <CardTitle open={card.open} onToggle={card.toggle} head className="h5 mb-3">
        <Clock4 size={17} aria-hidden /> Punctuality
      </CardTitle>
      {state.state === 'loading' && <Skeleton height={60} />}
      {s && (
        <>
          <div className="row g-3 mb-2">
            <div className="col-6">
              <div className="rv-stat-label">On time</div>
              <div className="fw-semibold fs-5">{s.punctuality_percent !== null ? `${s.punctuality_percent}%` : '—'}</div>
            </div>
            <div className="col-6">
              <div className="rv-stat-label">Average arrival delay</div>
              <div className="fw-semibold fs-5">{formatDelay(s.average_arrival_delay_minutes)}</div>
            </div>
          </div>
          {s.max_delay_station && (
            <p className="small text-muted-rv mb-2">
              Largest average delay: {formatDelay(s.max_delay_station.delay_minutes)} at {s.max_delay_station.name ?? s.max_delay_station.code}.
            </p>
          )}
          {data.stations.length > 0 && (
            <>
              <button type="button" className="btn btn-sm btn-rv-ghost" aria-expanded={open} onClick={() => setOpen((v) => !v)}>
                {open ? 'Hide stations' : `Average delay at ${data.stations.length} halts`}
              </button>
              {open && (
                <div className="table-responsive mt-2" style={{ maxHeight: 280 }}>
                  <table className="table rv-table table-sm mb-0">
                    <thead>
                      <tr>
                        <th scope="col">Station</th>
                        <th scope="col" className="text-end">
                          Arr
                        </th>
                        <th scope="col" className="text-end">
                          Dep
                        </th>
                      </tr>
                    </thead>
                    <tbody>
                      {data.stations.map((st) => (
                        <tr key={`${st.sequence}-${st.code}`}>
                          <td className="small">{st.name ?? st.code}</td>
                          <td className="text-end small rv-mono">{st.average_arrival_delay_minutes ?? '—'}</td>
                          <td className="text-end small rv-mono">{st.average_departure_delay_minutes ?? '—'}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                  <p className="small text-faint mt-1 mb-0">Average delay in minutes.</p>
                </div>
              )}
            </>
          )}
        </>
      )}
      <ProviderNote state={state} emptyText="No recent punctuality statistics for this train." />
    </section>
  );
}

export function CoachCard({ trainNumber, stops }: { trainNumber: string; stops: TrainStop[] }) {
  const halts = stops.filter((s) => s.is_halt && s.station);
  const [station, setStation] = useState('');
  const state = useProvider<CoachFormation>(`/trains/${trainNumber}/coaches`, station ? { station } : undefined);
  const data = providerData(state);
  const card = useCardCollapse(false);

  return (
    <section className="rv-card" aria-label="Coach position" {...card.cardProps}>
      <div className="rv-card-head d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <CardTitle open={card.open} onToggle={card.toggle}>
          <TrainTrack size={17} aria-hidden /> Coach position
        </CardTitle>
        <label className="d-flex align-items-center gap-2 small text-muted-rv">
          At station
          <select className="form-select form-select-sm" value={station} onChange={(e) => setStation(e.target.value)} style={{ maxWidth: 220 }}>
            <option value="">Train formation</option>
            {halts.map((s) => (
              <option key={s.sequence} value={s.station!.code}>
                {s.station!.name} ({s.station!.code})
              </option>
            ))}
          </select>
        </label>
      </div>
      {state.state === 'loading' && <Skeleton height={48} />}
      {data && (
        <>
          {data.station && (
            <p className="small mb-2">
              At {data.station.name ?? data.station.code}
              {data.station.platform && <> · platform {data.station.platform}</>}
              {data.reversal && <> · the train reverses here</>}
            </p>
          )}
          <ol className="rv-coaches" aria-label={`Coach order, ${data.coaches.length} coaches`}>
            {data.coaches.map((c, i) => (
              <li key={`${c.position ?? i}-${c.code}`} data-category={c.category ?? 'other'} title={`${c.code ?? ''} · ${c.class_name ?? c.class_type ?? ''}`}>
                <span className="rv-mono">{c.code}</span>
                {c.is_extra && <span className="visually-hidden"> (extra coach)</span>}
              </li>
            ))}
          </ol>
          <p className="small text-faint mb-0 mt-2">Engine end first. Hover a coach for its class.</p>
        </>
      )}
      <ProviderNote state={state} emptyText="No coach position is available for this train." />
    </section>
  );
}

type ToolQuery = { kind: 'seats' | 'fare'; from: string; to: string; date: string; class: string; quota: string };

export function TravelTools({ trainNumber, stops, schedule, today }: { trainNumber: string; stops: TrainStop[]; schedule: TrainSchedule | null; today: string }) {
  const halts = stops.filter((s) => s.is_halt && s.station);
  const classes = schedule?.train.classes.length ? schedule.train.classes : FALLBACK_CLASSES;
  const [from, setFrom] = useState(halts[0]?.station?.code ?? '');
  const [to, setTo] = useState(halts[halts.length - 1]?.station?.code ?? '');
  const [date, setDate] = useState(addDays(today, 1));
  const [cls, setCls] = useState('');
  const [quota, setQuota] = useState('GN');
  const [query, setQuery] = useState<ToolQuery | null>(null);
  const chosenClass = cls || classes[0];

  const fromIndex = halts.findIndex((s) => s.station?.code === from);
  const destinations = halts.filter((_, i) => i > fromIndex);
  // A destination before the new origin falls back to the last halt.
  const toCode = destinations.some((s) => s.station?.code === to) ? to : (destinations[destinations.length - 1]?.station?.code ?? '');
  const valid = Boolean(from && toCode && from !== toCode);

  const params = useMemo(
    () => (query ? { from: query.from, to: query.to, date: query.date, class: query.class, quota: query.quota } : undefined),
    [query],
  );
  const seats = useProvider<SeatAvailability>(query?.kind === 'seats' ? `/trains/${trainNumber}/seats` : null, params);
  const fare = useProvider<FareQuote>(query?.kind === 'fare' ? `/trains/${trainNumber}/fare` : null, params);

  const card = useCardCollapse(false);

  const submit = (kind: ToolQuery['kind']) => (e?: FormEvent) => {
    e?.preventDefault();
    if (valid) setQuery({ kind, from, to: toCode, date, class: chosenClass, quota });
  };

  return (
    <section className="rv-card" aria-label="Seat availability and fare" {...card.cardProps}>
      <CardTitle open={card.open} onToggle={card.toggle} head className="h5 mb-3">
        <Armchair size={17} aria-hidden /> Seats & fare
      </CardTitle>
      <form className="row g-2 align-items-end" onSubmit={submit('seats')}>
        <div className="col-6 col-md-3">
          <label className="form-label small text-muted-rv" htmlFor="tool-from">
            From
          </label>
          <select id="tool-from" className="form-select form-select-sm" value={from} onChange={(e) => setFrom(e.target.value)}>
            {halts.slice(0, -1).map((s) => (
              <option key={s.sequence} value={s.station!.code}>
                {s.station!.name} ({s.station!.code})
              </option>
            ))}
          </select>
        </div>
        <div className="col-6 col-md-3">
          <label className="form-label small text-muted-rv" htmlFor="tool-to">
            To
          </label>
          <select id="tool-to" className="form-select form-select-sm" value={toCode} onChange={(e) => setTo(e.target.value)}>
            {destinations.map((s) => (
              <option key={s.sequence} value={s.station!.code}>
                {s.station!.name} ({s.station!.code})
              </option>
            ))}
          </select>
        </div>
        <div className="col-6 col-md-2">
          <span className="form-label small text-muted-rv d-block">Journey date</span>
          <DatePicker value={date} onChange={setDate} today={today} label="Journey date for seats and fare" />
        </div>
        <div className="col-3 col-md-1">
          <label className="form-label small text-muted-rv" htmlFor="tool-class">
            Class
          </label>
          <select id="tool-class" className="form-select form-select-sm" value={chosenClass} onChange={(e) => setCls(e.target.value)}>
            {classes.map((c) => (
              <option key={c}>{c}</option>
            ))}
          </select>
        </div>
        <div className="col-3 col-md-1">
          <label className="form-label small text-muted-rv" htmlFor="tool-quota">
            Quota
          </label>
          <select id="tool-quota" className="form-select form-select-sm" value={quota} onChange={(e) => setQuota(e.target.value)}>
            {QUOTAS.map((q) => (
              <option key={q.code} value={q.code} title={q.label}>
                {q.code}
              </option>
            ))}
          </select>
        </div>
        <div className="col-12 col-md-2 d-flex gap-2">
          <button type="submit" className="btn btn-sm btn-rv flex-fill" disabled={!valid}>
            Seats
          </button>
          <button type="button" className="btn btn-sm btn-rv-ghost flex-fill" disabled={!valid} onClick={submit('fare')}>
            <IndianRupee size={13} aria-hidden /> Fare
          </button>
        </div>
      </form>

      <div aria-live="polite" className="mt-3">
        {query?.kind === 'seats' && <SeatResults state={seats} query={query} />}
        {query?.kind === 'fare' && <FareResult state={fare} query={query} />}
      </div>
      {schedule === null && (
        <p className="small text-faint mb-0 mt-2">Classes shown are common ones; this train&apos;s classes are not listed.</p>
      )}
    </section>
  );
}

const STATUS_TONE: Record<string, string> = { AVAILABLE: 'reported', RAC: 'estimated', WAITLIST: 'unknown', REGRET: 'danger' };

function SeatResults({ state, query }: { state: ProviderState<SeatAvailability>; query: ToolQuery }) {
  const data = providerData(state);
  if (state.state === 'loading') return <Skeleton height={80} />;
  return (
    <>
      {data && (
        <>
          <h3 className="h6">
            {query.class} · {query.quota} · {query.from} → {query.to}
          </h3>
          <ul className="rv-seat-calendar">
            {data.calendar.map((c) => (
              <li key={c.date} data-tone={STATUS_TONE[c.status_code ?? ''] ?? 'unknown'} data-selected={c.date === query.date || undefined}>
                <span className="small text-muted-rv">{formatJourneyDate(c.date)}</span>
                <span className="fw-semibold rv-mono">{c.status ?? '—'}</span>
                <span className="small">
                  {c.status_code === 'AVAILABLE' && c.available_seats !== null
                    ? `${c.available_seats} available`
                    : c.status_code === 'REGRET'
                      ? 'No more bookings'
                      : c.status_code === 'RAC'
                        ? 'RAC (shared berth)'
                        : c.status_code === 'WAITLIST'
                          ? 'Waitlist'
                          : (c.status_code ?? '')}
                </span>
              </li>
            ))}
          </ul>
        </>
      )}
      <ProviderNote state={state} emptyText="No availability was found for this train, stations, class and date." />
    </>
  );
}

function FareResult({ state, query }: { state: ProviderState<FareQuote>; query: ToolQuery }) {
  const data = providerData(state);
  if (state.state === 'loading') return <Skeleton height={80} />;
  return (
    <>
      {data && (
        <div className="row g-3 align-items-start">
          <div className="col-md-4">
            <div className="rv-stat-label">
              Total fare · {query.class} · {query.quota}
            </div>
            <div className="fw-semibold fs-4">{formatInr(data.total_fare)}</div>
            <div className="small text-muted-rv">
              {query.from} → {query.to}
              {data.distance_km !== null && <> · {data.distance_km} km</>}
            </div>
          </div>
          <div className="col-md-8">
            <table className="table rv-table table-sm mb-0">
              <tbody>
                {Object.entries(data.breakdown)
                  .filter(([, v]) => v > 0)
                  .map(([k, v]) => (
                    <tr key={k}>
                      <td className="small">{humanise(k)}</td>
                      <td className="text-end small rv-mono">{formatInr(v)}</td>
                    </tr>
                  ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
      <ProviderNote state={state} emptyText="The fare could not be calculated for this journey." />
    </>
  );
}
