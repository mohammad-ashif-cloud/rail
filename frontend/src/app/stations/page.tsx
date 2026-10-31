import type { Metadata } from 'next';
import Link from 'next/link';
import { Suspense } from 'react';
import { MapPin, Warehouse } from 'lucide-react';
import { searchStations } from '@/lib/api/server';
import { describeError } from '@/lib/api/errors';
import type { Paginated, Station } from '@/lib/api/types';
import { PageHeader } from '@/components/ui/PageHeader';
import { SearchForm } from '@/components/ui/SearchForm';
import { ListSkeleton } from '@/components/ui/Skeleton';
import { StateMessage } from '@/components/ui/StateMessage';
import { Pagination } from '@/components/ui/Pagination';

export const metadata: Metadata = {
  title: 'Stations',
  description: 'Search Indian railway stations by name or code and view their scheduled arrivals and departures.',
  alternates: { canonical: '/stations' },
};

type SearchParams = Promise<{ q?: string; page?: string }>;

async function Results({ searchParams }: { searchParams: SearchParams }) {
  const { q = '', page = '1' } = await searchParams;
  const query = q.trim();
  if (query.length < 2) {
    return (
      <StateMessage
        icon={<Warehouse size={22} />}
        title="Search for a station"
        description="Enter a station code (for example NDLS) or part of a name such as “Howrah”."
      />
    );
  }

  let result: Paginated<Station>;
  try {
    result = await searchStations(query, Math.max(1, Number.parseInt(page, 10) || 1));
  } catch (error) {
    return <StateMessage tone="error" title="Search is unavailable" description={describeError(error)} />;
  }

  if (result.data.length === 0) {
    return <StateMessage title={`No stations match “${query}”`} description="Try the station code or a shorter name." />;
  }

  return (
    <>
      <p className="small text-muted-rv mb-2">
        {result.meta.total} station{result.meta.total === 1 ? '' : 's'} found
      </p>
      <div className="row g-2">
        {result.data.map((s) => (
          <div key={s.code} className="col-md-6">
            <Link href={`/stations/${s.code}`} className="rv-card rv-card-tight rv-card-link h-100">
              <div className="d-flex align-items-center gap-3">
                <span className="rv-mono text-info fw-semibold" style={{ minWidth: 52 }}>
                  {s.code}
                </span>
                <div className="min-w-0">
                  <div className="fw-semibold text-truncate">{s.name}</div>
                  <div className="small text-muted-rv d-flex gap-2 align-items-center">
                    {s.state ?? 'State not recorded'}
                    {s.railway_zone && <span className="rv-chip py-0">{s.railway_zone}</span>}
                    {!s.has_coordinates && (
                      <span className="text-faint">
                        <MapPin size={12} aria-hidden /> no coordinates
                      </span>
                    )}
                  </div>
                </div>
              </div>
            </Link>
          </div>
        ))}
      </div>
      <Pagination basePath="/stations" params={{ q: query }} page={result.meta.current_page} lastPage={result.meta.last_page} />
    </>
  );
}

async function SearchBox({ searchParams }: { searchParams: SearchParams }) {
  const { q = '' } = await searchParams;
  return <SearchForm action="/stations" defaultValue={q} placeholder="Station name or code" label="Search stations" />;
}

export default function StationsPage({ searchParams }: { searchParams: SearchParams }) {
  return (
    <div className="container-xxl pb-5">
      <PageHeader eyebrow="Stations" title="Find a station" description="About 9,000 stations from the open datameet dataset, most with map coordinates.">
        <Suspense fallback={<SearchForm action="/stations" placeholder="Station name or code" label="Search stations" />}>
          <SearchBox searchParams={searchParams} />
        </Suspense>
      </PageHeader>
      <Suspense fallback={<ListSkeleton />}>
        <Results searchParams={searchParams} />
      </Suspense>
    </div>
  );
}
