import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { Suspense } from 'react';
import { ArrowRight, Clock3, Gauge, Ruler } from 'lucide-react';
import { getTrain, getTrainRoute } from '@/lib/api/server';
import { formatDuration } from '@/lib/format';
import { JourneyTracker } from '@/components/trains/JourneyTracker';
import { RouteMap } from '@/components/trains/RouteMap';
import { SaveTrainButton } from '@/components/trains/SaveTrainButton';
import { Banner } from '@/components/ui/Banner';
import { ListSkeleton, Skeleton } from '@/components/ui/Skeleton';

type Params = Promise<{ number: string }>;

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const { number } = await params;
  const train = /^[0-9A-Za-z]{4,6}$/.test(number) ? await getTrain(number) : null;
  if (!train) return { title: 'Train not found', robots: { index: false } };
  const title = `${train.train_number} ${train.name}`;
  const description = `Route, timetable and journey status for ${train.name} (${train.train_number}) from ${train.source?.name ?? 'origin'} to ${train.destination?.name ?? 'destination'}.`;
  return {
    title,
    description,
    alternates: { canonical: `/trains/${train.train_number}` },
    openGraph: { title, description, url: `/trains/${train.train_number}` },
  };
}

async function TrainDetail({ params }: { params: Params }) {
  const { number } = await params;
  if (!/^[0-9A-Za-z]{4,6}$/.test(number)) notFound();
  const route = await getTrainRoute(number);
  if (!route) notFound();
  const { train, stops } = route;
  const halts = stops.filter((s) => s.is_halt).length;
  const maxDay = Math.max(1, ...stops.map((s) => s.day));

  // TrainTrip is a valid schema.org type; values come straight from the timetable data.
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'TrainTrip',
    trainNumber: train.train_number,
    trainName: train.name,
    ...(train.source && { departureStation: { '@type': 'TrainStation', name: train.source.name } }),
    ...(train.destination && { arrivalStation: { '@type': 'TrainStation', name: train.destination.name } }),
  };

  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd).replace(/</g, '\\u003c') }} />
      <header className="rv-page-header">
        <div className="rv-eyebrow">
          <Link href="/trains" className="text-decoration-none">
            Trains
          </Link>{' '}
          / {train.train_number}
        </div>
        <div className="d-flex flex-wrap justify-content-between gap-3 align-items-start">
          <div>
            <h1 className="h2 mb-2">
              <span className="rv-mono text-info me-2">{train.train_number}</span>
              {train.name}
            </h1>
            <div className="d-flex flex-wrap gap-2 align-items-center text-muted-rv">
              {train.source && <Link href={`/stations/${train.source.code}`}>{train.source.name}</Link>}
              <ArrowRight size={14} aria-hidden />
              {train.destination && <Link href={`/stations/${train.destination.code}`}>{train.destination.name}</Link>}
            </div>
          </div>
          <SaveTrainButton trainNumber={train.train_number} />
        </div>
        <div className="d-flex flex-wrap gap-2 mt-3">
          {train.train_type && <span className="rv-chip">{train.train_type}</span>}
          {train.distance_km && (
            <span className="rv-chip">
              <Ruler size={13} aria-hidden /> {train.distance_km} km
            </span>
          )}
          {train.duration_minutes && (
            <span className="rv-chip">
              <Clock3 size={13} aria-hidden /> {formatDuration(train.duration_minutes)}
            </span>
          )}
          <span className="rv-chip">
            <Gauge size={13} aria-hidden /> {halts} halts
          </span>
          {train.classes.map((c) => (
            <span key={c} className="rv-chip rv-mono">
              {c}
            </span>
          ))}
        </div>
      </header>

      <div className="row g-4">
        <div className="col-lg-7">
          <JourneyTracker trainNumber={train.train_number} stops={stops} maxDay={maxDay} />
        </div>
        <div className="col-lg-5">
          <section className="rv-card mb-3" aria-label="Route map">
            <h2 className="h5 mb-3">Route</h2>
            <RouteMap stops={stops} />
            <p className="small text-faint mt-2 mb-0">{route.geometry.properties.note}</p>
          </section>
          <Banner tone="info">
            Timetable from the {train.data_source === 'datameet-2016' ? 'datameet open dataset (about 2016)' : train.data_source}. Times,
            stops and running days may have changed. Check official Indian Railways sources before travelling.
          </Banner>
          {train.return_train_number && (
            <p className="small mt-3">
              Return service:{' '}
              <Link href={`/trains/${train.return_train_number}`} className="rv-mono">
                {train.return_train_number}
              </Link>
            </p>
          )}
        </div>
      </div>
    </>
  );
}

export default function TrainPage({ params }: { params: Params }) {
  return (
    <div className="container-xxl pb-5">
      <Suspense
        fallback={
          <div className="pt-5">
            <Skeleton height={34} width="60%" className="mb-3" />
            <Skeleton height={16} width="40%" className="mb-4" />
            <ListSkeleton rows={4} />
          </div>
        }
      >
        <TrainDetail params={params} />
      </Suspense>
    </div>
  );
}
