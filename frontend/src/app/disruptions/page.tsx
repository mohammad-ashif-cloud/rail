import type { Metadata } from 'next';
import Link from 'next/link';
import { Suspense } from 'react';
import { TriangleAlert } from 'lucide-react';
import { getDisruptions } from '@/lib/api/server';
import { describeError } from '@/lib/api/errors';
import type { Disruption } from '@/lib/api/types';
import { formatLocalTime } from '@/lib/format';
import { formatJourneyDate } from '@/lib/journey/dates';
import { disruptionDetail, disruptionLabel, disruptionTone } from '@/lib/trains/disruptions';
import { PageHeader } from '@/components/ui/PageHeader';
import { ListSkeleton } from '@/components/ui/Skeleton';
import { StateMessage } from '@/components/ui/StateMessage';

export const metadata: Metadata = {
  title: 'Disruptions',
  description: 'Train cancellations, partial cancellations, diversions and reschedules reported by Indian Railways.',
  alternates: { canonical: '/disruptions' },
};

type SearchParams = Promise<{ type?: string; q?: string }>;

const FILTERS = [
  { value: 'all', label: 'All' },
  { value: 'cancelled', label: 'Cancelled' },
  { value: 'partially_cancelled', label: 'Partially cancelled' },
  { value: 'diverted', label: 'Diverted' },
  { value: 'rescheduled', label: 'Rescheduled' },
] as const;

function matches(d: Disruption, q: string): boolean {
  if (!q) return true;
  const needle = q.toLowerCase();
  return [d.number, d.name, d.source?.code, d.destination?.code, d.source?.name, d.destination?.name].some((v) => v?.toLowerCase().includes(needle));
}

async function DisruptionList({ searchParams }: { searchParams: SearchParams }) {
  const { type: rawType = 'all', q: rawQ = '' } = await searchParams;
  const type = FILTERS.some((f) => f.value === rawType) ? rawType : 'all';
  const q = rawQ.trim().slice(0, 40);

  let payload;
  try {
    payload = await getDisruptions(type);
  } catch (error) {
    return <StateMessage tone="error" title="Disruptions are unavailable" description={describeError(error)} />;
  }
  if (payload.meta.status !== 'ok' || !payload.data) {
    return <StateMessage tone="error" title="Disruptions are unavailable" description={payload.meta.message ?? 'Please try again later.'} />;
  }

  const { summary, trains } = payload.data;
  const shown = trains.filter((d) => matches(d, q));

  return (
    <>
      {summary && (
        <div className="row g-3 mb-4">
          {(
            [
              ['Cancelled', summary.cancelled],
              ['Partially cancelled', summary.partially_cancelled],
              ['Diverted', summary.diverted],
              ['Rescheduled', summary.rescheduled],
            ] as const
          ).map(([label, n]) => (
            <div key={label} className="col-6 col-md-3">
              <div className="rv-card py-3">
                <div className="rv-stat-label">{label}</div>
                <div className="fs-4 fw-semibold">{n ?? '—'}</div>
              </div>
            </div>
          ))}
        </div>
      )}

      <nav className="d-flex flex-wrap gap-2 mb-3" aria-label="Filter by type">
        {FILTERS.map((f) => (
          <Link
            key={f.value}
            href={`/disruptions?type=${f.value}${q ? `&q=${encodeURIComponent(q)}` : ''}`}
            className="rv-chip text-decoration-none"
            aria-current={type === f.value ? 'page' : undefined}
          >
            {f.label}
          </Link>
        ))}
      </nav>

      {shown.length === 0 ? (
        <StateMessage title="No matching disruptions" description={q ? `Nothing matches “${q}”.` : 'No active disruptions of this type are reported.'} />
      ) : (
        <ul className="list-unstyled d-flex flex-column gap-2 mb-0">
          {shown.map((d) => (
            <li key={`${d.number}-${d.journey_date}-${d.primary_type}`} className="rv-disruption" data-tone={disruptionTone(d.primary_type)}>
              <TriangleAlert size={16} aria-hidden className="flex-shrink-0 mt-1" />
              <div className="min-w-0">
                <div className="d-flex flex-wrap gap-2 align-items-baseline">
                  <span className="fw-semibold">{disruptionLabel(d.primary_type)}</span>
                  {d.in_dataset ? (
                    <Link href={`/trains/${d.number}`} className="text-decoration-none">
                      <span className="rv-mono text-info">{d.number}</span> <span className="text-body">{d.name}</span>
                    </Link>
                  ) : (
                    <span>
                      <span className="rv-mono text-info">{d.number}</span> <span className="text-body">{d.name}</span>
                    </span>
                  )}
                </div>
                <div className="small text-muted-rv">
                  {d.source?.code ?? '—'} → {d.destination?.code ?? '—'}
                  {d.journey_date && <> · journey starting {formatJourneyDate(d.journey_date)}</>}
                </div>
                {disruptionDetail(d) && <div className="small">{disruptionDetail(d)}</div>}
                {d.updated_at && <div className="small text-faint">Updated {formatLocalTime(d.updated_at, true)} IST</div>}
              </div>
            </li>
          ))}
        </ul>
      )}
      <p className="small text-faint mt-3 mb-0">
        {payload.meta.notice}
        {summary?.updated_at && <> List updated {formatLocalTime(summary.updated_at, true)} IST.</>}
      </p>
    </>
  );
}

async function SearchBox({ searchParams }: { searchParams: SearchParams }) {
  const { type = 'all', q = '' } = await searchParams;
  return <SearchFields type={type} q={q} />;
}

function SearchFields({ type = 'all', q = '' }: { type?: string; q?: string }) {
  return (
    <form action="/disruptions" method="get" className="d-flex gap-2" style={{ maxWidth: 480 }} role="search">
      <input type="hidden" name="type" value={type} />
      <label htmlFor="disruption-q" className="visually-hidden">
        Train number, name or station code
      </label>
      <input id="disruption-q" name="q" className="form-control" defaultValue={q} placeholder="Train number, name or station code" maxLength={40} />
      <button type="submit" className="btn btn-rv">
        Filter
      </button>
    </form>
  );
}

export default function DisruptionsPage({ searchParams }: { searchParams: SearchParams }) {
  return (
    <div className="container-xxl pb-5">
      <PageHeader
        eyebrow="Disruptions"
        title="Cancellations, diversions & reschedules"
        description="Service changes Indian Railways has announced, via RailRadar. Always check official sources before travelling."
      >
        <Suspense fallback={<SearchFields />}>
          <SearchBox searchParams={searchParams} />
        </Suspense>
      </PageHeader>
      <Suspense fallback={<ListSkeleton rows={6} />}>
        <DisruptionList searchParams={searchParams} />
      </Suspense>
    </div>
  );
}
