import type { Metadata } from 'next';
import Link from 'next/link';
import { Suspense } from 'react';
import { ArrowLeftRight, Route as RouteIcon } from 'lucide-react';
import { getCurrentTrainsBetween, getTrainsBetween } from '@/lib/api/server';
import type { RunDay } from '@/lib/api/types';
import { describeError } from '@/lib/api/errors';
import { formatDuration } from '@/lib/format';
import { Banner } from '@/components/ui/Banner';
import { PageHeader } from '@/components/ui/PageHeader';
import { ListSkeleton } from '@/components/ui/Skeleton';
import { StateMessage } from '@/components/ui/StateMessage';

export const metadata: Metadata = {
  title: 'Routes',
  description: 'Find trains scheduled between two Indian railway stations and explore their routes.',
  alternates: { canonical: '/routes' },
};

type SearchParams = Promise<{ from?: string; to?: string }>;
const CODE = /^[A-Za-z0-9]{1,8}$/;

async function Results({ searchParams }: { searchParams: SearchParams }) {
  const { from = '', to = '' } = await searchParams;
  if (!from && !to) {
    return (
      <StateMessage
        icon={<RouteIcon size={22} />}
        title="Choose two stations"
        description="Enter origin and destination station codes, for example NDLS to BCT. Look up codes on the Stations page."
      />
    );
  }
  if (!CODE.test(from) || !CODE.test(to) || from.toUpperCase() === to.toUpperCase()) {
    return <StateMessage tone="error" title="Check the station codes" description="Use two different station codes of up to 8 letters or digits." />;
  }

  let result;
  try {
    result = await getTrainsBetween(from.toUpperCase(), to.toUpperCase());
  } catch (error) {
    return <StateMessage tone="error" title="Route search is unavailable" description={describeError(error)} />;
  }
  if (!result) {
    return <StateMessage tone="error" title="Station not found" description="One of the station codes does not exist in the dataset." />;
  }
  if (result.data.length === 0) {
    return (
      <StateMessage
        title={`No direct trains from ${result.meta.from.name} to ${result.meta.to.name}`}
        description="No train in the dataset halts at both stations in this direction."
      />
    );
  }

  return (
    <>
      <div className="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h2 className="h5 mb-0">
          {result.meta.from.name} <span className="text-faint">→</span> {result.meta.to.name}
          <span className="text-muted-rv fw-normal ms-2 small">{result.meta.count} trains</span>
        </h2>
        <Link className="btn btn-sm btn-rv-ghost d-inline-flex gap-2 align-items-center" href={`/routes?from=${result.meta.to.code}&to=${result.meta.from.code}`}>
          <ArrowLeftRight size={14} /> Reverse
        </Link>
      </div>
      <Banner tone="info">{result.meta.notice}</Banner>
      <div className="table-responsive mt-3">
        <table className="table rv-table table-hover align-middle">
          <thead>
            <tr>
              <th scope="col">Train</th>
              <th scope="col" className="text-end">
                Departs
              </th>
              <th scope="col" className="text-end">
                Arrives
              </th>
              <th scope="col" className="text-end d-none d-sm-table-cell">
                Duration
              </th>
              <th scope="col" className="text-end d-none d-md-table-cell">
                Halts between
              </th>
            </tr>
          </thead>
          <tbody>
            {result.data.map((r) => (
              <tr key={r.train_number}>
                <td>
                  <Link href={`/trains/${r.train_number}`} className="text-decoration-none">
                    <span className="rv-mono text-info me-2">{r.train_number}</span>
                    <span className="text-body">{r.name}</span>
                  </Link>
                </td>
                <td className="text-end rv-mono">{r.departs ?? '—'}</td>
                <td className="text-end rv-mono">
                  {r.arrives ?? '—'}
                  {r.day_difference > 0 && <sup className="text-faint ms-1">+{r.day_difference}</sup>}
                </td>
                <td className="text-end d-none d-sm-table-cell">{formatDuration(r.duration_minutes)}</td>
                <td className="text-end d-none d-md-table-cell">{r.stops_between}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </>
  );
}

const DAYS: RunDay[] = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

function RunDays({ days }: { days: RunDay[] | null }) {
  if (!days || days.length === 0) return <span className="text-faint">—</span>;
  if (days.length === 7) return <span>Daily</span>;
  return (
    <span className="rv-mono" aria-label={`Runs on ${days.join(', ')}`}>
      {DAYS.map((d) => (
        <span key={d} className={days.includes(d) ? 'text-body' : 'text-faint'}>
          {d.charAt(0).toUpperCase()}
        </span>
      ))}
    </span>
  );
}

/** The same search on RailRadar's current timetable: includes newer services and running days. */
async function CurrentResults({ searchParams }: { searchParams: SearchParams }) {
  const { from = '', to = '' } = await searchParams;
  if (!CODE.test(from) || !CODE.test(to) || from.toUpperCase() === to.toUpperCase()) return null;

  let payload;
  try {
    payload = await getCurrentTrainsBetween(from.toUpperCase(), to.toUpperCase());
  } catch {
    return null;
  }
  if (payload.meta.status !== 'ok' || !payload.data) {
    return payload.meta.status === 'disabled' ? null : <p className="small text-faint mt-4">Current timetable: {payload.meta.message}</p>;
  }
  const trains = payload.data.trains;

  return (
    <section className="mt-5" aria-label="Current timetable">
      <h2 className="h5 mb-1">Current timetable</h2>
      <p className="small text-muted-rv mb-3">
        {payload.meta.notice} {trains.length} {trains.length === 1 ? 'train' : 'trains'}.
      </p>
      {trains.length === 0 ? (
        <StateMessage title="No direct trains in the current timetable" description="No train in the current timetable halts at both stations in this direction." />
      ) : (
        <div className="table-responsive">
          <table className="table rv-table table-hover align-middle">
            <thead>
              <tr>
                <th scope="col">Train</th>
                <th scope="col" className="text-end">
                  Departs
                </th>
                <th scope="col" className="text-end">
                  Arrives
                </th>
                <th scope="col" className="text-end d-none d-sm-table-cell">
                  Duration
                </th>
                <th scope="col" className="d-none d-md-table-cell">
                  Runs
                </th>
              </tr>
            </thead>
            <tbody>
              {trains.map((t) => (
                <tr key={t.number}>
                  <td>
                    <span className="rv-mono text-info me-2">{t.number}</span>
                    <span className="text-body">{t.name}</span>
                    {t.type && <div className="small text-faint">{t.type}</div>}
                  </td>
                  <td className="text-end rv-mono">{t.departs ?? '—'}</td>
                  <td className="text-end rv-mono">
                    {t.arrives ?? '—'}
                    {t.arrival_day !== null && t.departure_day !== null && t.arrival_day > t.departure_day && (
                      <sup className="text-faint ms-1">+{t.arrival_day - t.departure_day}</sup>
                    )}
                  </td>
                  <td className="text-end d-none d-sm-table-cell">{formatDuration(t.duration_minutes)}</td>
                  <td className="d-none d-md-table-cell small">
                    <RunDays days={t.run_days} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

async function RouteForm({ searchParams }: { searchParams: SearchParams }) {
  const { from = '', to = '' } = await searchParams;
  return <RouteFormFields from={from} to={to} />;
}

function RouteFormFields({ from = '', to = '' }: { from?: string; to?: string }) {
  return (
    <form action="/routes" method="get" className="row g-2 align-items-end" style={{ maxWidth: 720 }}>
      <div className="col-sm-5">
        <label htmlFor="from" className="rv-stat-label mb-1 d-block">
          From (station code)
        </label>
        <input id="from" name="from" className="form-control form-control-lg text-uppercase" defaultValue={from} placeholder="NDLS" maxLength={8} required />
      </div>
      <div className="col-sm-5">
        <label htmlFor="to" className="rv-stat-label mb-1 d-block">
          To (station code)
        </label>
        <input id="to" name="to" className="form-control form-control-lg text-uppercase" defaultValue={to} placeholder="BCT" maxLength={8} required />
      </div>
      <div className="col-sm-2 d-grid">
        <button type="submit" className="btn btn-rv btn-lg">
          Find
        </button>
      </div>
    </form>
  );
}

export default function RoutesPage({ searchParams }: { searchParams: SearchParams }) {
  return (
    <div className="container-xxl pb-5">
      <PageHeader eyebrow="Routes" title="Trains between stations" description="Direct services that halt at both stations, in timetable order.">
        <Suspense fallback={<RouteFormFields />}>
          <RouteForm searchParams={searchParams} />
        </Suspense>
      </PageHeader>
      <Suspense fallback={<ListSkeleton />}>
        <Results searchParams={searchParams} />
      </Suspense>
      <Suspense fallback={null}>
        <CurrentResults searchParams={searchParams} />
      </Suspense>
    </div>
  );
}
