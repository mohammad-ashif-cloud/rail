import type { Metadata } from 'next';
import { Suspense } from 'react';
import { TrainFront } from 'lucide-react';
import { searchTrains } from '@/lib/api/server';
import { describeError } from '@/lib/api/errors';
import type { Paginated, Train } from '@/lib/api/types';
import { PageHeader } from '@/components/ui/PageHeader';
import { SearchForm } from '@/components/ui/SearchForm';
import { ListSkeleton } from '@/components/ui/Skeleton';
import { StateMessage } from '@/components/ui/StateMessage';
import { Pagination } from '@/components/ui/Pagination';
import { TrainCard } from '@/components/trains/TrainCard';

export const metadata: Metadata = {
  title: 'Trains',
  description: 'Search Indian trains by number or name and open their route, timetable and journey status.',
  alternates: { canonical: '/trains' },
};

type SearchParams = Promise<{ q?: string; page?: string }>;

async function Results({ searchParams }: { searchParams: SearchParams }) {
  const { q = '', page = '1' } = await searchParams;
  const query = q.trim();

  if (query.length < 2) {
    return (
      <StateMessage
        icon={<TrainFront size={22} />}
        title="Search for a train"
        description="Enter a train number (for example 12951) or part of a name such as “Rajdhani” or “Shatabdi”."
      />
    );
  }

  let result: Paginated<Train>;
  try {
    result = await searchTrains(query, Math.max(1, Number.parseInt(page, 10) || 1));
  } catch (error) {
    return <StateMessage tone="error" title="Search is unavailable" description={describeError(error)} />;
  }

  if (result.data.length === 0) {
    return <StateMessage title={`No trains match “${query}”`} description="Check the number or try a shorter part of the name." />;
  }
  return (
    <>
      <p className="small text-muted-rv mb-2">
        {result.meta.total} train{result.meta.total === 1 ? '' : 's'} found
      </p>
      <div className="d-flex flex-column gap-2">
        {result.data.map((train) => (
          <TrainCard key={train.train_number} train={train} />
        ))}
      </div>
      <Pagination basePath="/trains" params={{ q: query }} page={result.meta.current_page} lastPage={result.meta.last_page} />
    </>
  );
}

async function SearchBox({ searchParams }: { searchParams: SearchParams }) {
  const { q = '' } = await searchParams;
  return <SearchForm action="/trains" defaultValue={q} placeholder="Train number or name" label="Search trains" />;
}

export default function TrainsPage({ searchParams }: { searchParams: SearchParams }) {
  return (
    <div className="container-xxl pb-5">
      <PageHeader
        eyebrow="Trains"
        title="Find a train"
        description="Timetables come from the open datameet dataset (about 2016). Numbers, names and stops may have changed since then."
      >
        <Suspense fallback={<SearchForm action="/trains" placeholder="Train number or name" label="Search trains" />}>
          <SearchBox searchParams={searchParams} />
        </Suspense>
      </PageHeader>
      <Suspense fallback={<ListSkeleton />}>
        <Results searchParams={searchParams} />
      </Suspense>
    </div>
  );
}
