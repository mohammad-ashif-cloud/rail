import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { Suspense } from 'react';
import { ArrowRight, Clock3, Gauge, Ruler } from 'lucide-react';
import { getTrain, getTrainRoute } from '@/lib/api/server';
import type { TrainStop } from '@/lib/api/types';
import { formatDuration } from '@/lib/format';
import { JourneyTracker } from '@/components/trains/JourneyTracker';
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
  const current = route.timetable?.source === 'railradar';
  // With the current timetable, distance and duration come from its stops (the train record is from 2016).
  const distanceKm = current ? (stops[stops.length - 1]?.distance_km ?? null) : train.distance_km;
  const durationMinutes = current ? journeyMinutes(stops) : train.duration_minutes;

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
          {distanceKm && (
            <span className="rv-chip">
              <Ruler size={13} aria-hidden /> {Math.round(distanceKm)} km
            </span>
          )}
          {durationMinutes && (
            <span className="rv-chip">
              <Clock3 size={13} aria-hidden /> {formatDuration(durationMinutes)}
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

      <JourneyTracker
        trainNumber={train.train_number}
        trainName={train.name}
        timetableLabel={route.timetable?.label}
        timetableSource={route.timetable?.source}
        stops={stops}
        aside={
          <>
            <Banner tone="info">
              {current ? (
                <>
                  Stops and times from RailRadar&apos;s current timetable. Platforms and timings can change on the day; check official Indian
                  Railways sources before travelling.
                </>
              ) : (
                <>
                  Timetable from the {train.data_source === 'datameet-2016' ? 'datameet open dataset (about 2016)' : train.data_source}: the
                  current timetable is unavailable right now. Times, stops and running days may have changed. Check official Indian Railways
                  sources before travelling.
                </>
              )}
            </Banner>
            {route.geometry.properties.stations_without_coordinates > 0 && (
              <p className="small text-faint mt-2 mb-0">
                {route.geometry.properties.stations_without_coordinates} route point(s) have no coordinates in the dataset and are not
                drawn on the map.
              </p>
            )}
            {train.return_train_number && (
              <p className="small mt-3 mb-0">
                Return service:{' '}
                <Link href={`/trains/${train.return_train_number}`} className="rv-mono">
                  {train.return_train_number}
                </Link>
              </p>
            )}
          </>
        }
      />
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

/** First departure to last arrival in minutes, from clock times and day numbers (null when incomplete). */
function journeyMinutes(stops: TrainStop[]): number | null {
  const first = stops[0];
  const last = stops[stops.length - 1];
  const dep = first?.departure_time;
  const arr = last?.arrival_time;
  if (!dep || !arr) return null;
  const minutes = (t: string) => Number(t.slice(0, 2)) * 60 + Number(t.slice(3, 5));
  const total = (last.day - first.day) * 1440 + minutes(arr) - minutes(dep);
  return total > 0 ? total : null;
}
