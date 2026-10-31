import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { Suspense } from 'react';
import { MapPin } from 'lucide-react';
import { getStation } from '@/lib/api/server';
import { StationBoard } from '@/components/stations/StationBoard';
import { ListSkeleton, Skeleton } from '@/components/ui/Skeleton';

type Params = Promise<{ code: string }>;

const valid = (code: string) => /^[A-Za-z0-9]{1,8}$/.test(code);

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const { code } = await params;
  const station = valid(code) ? await getStation(code) : null;
  if (!station) return { title: 'Station not found', robots: { index: false } };
  const title = `${station.name} (${station.code})`;
  const description = `Scheduled arrivals and departures at ${station.name} (${station.code})${station.state ? `, ${station.state}` : ''}.`;
  return { title, description, alternates: { canonical: `/stations/${station.code}` }, openGraph: { title, description, url: `/stations/${station.code}` } };
}

async function StationDetail({ params }: { params: Params }) {
  const { code } = await params;
  if (!valid(code)) notFound();
  const station = await getStation(code);
  if (!station) notFound();

  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'TrainStation',
    name: station.name,
    identifier: station.code,
    ...(station.has_coordinates && { geo: { '@type': 'GeoCoordinates', latitude: station.latitude, longitude: station.longitude } }),
    ...(station.state && { address: { '@type': 'PostalAddress', addressRegion: station.state, addressCountry: 'IN' } }),
  };

  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd).replace(/</g, '\\u003c') }} />
      <header className="rv-page-header">
        <div className="rv-eyebrow">
          <Link href="/stations" className="text-decoration-none">
            Stations
          </Link>{' '}
          / {station.code}
        </div>
        <h1 className="h2 mb-2">
          {station.name} <span className="rv-mono text-info fs-4">{station.code}</span>
        </h1>
        <div className="d-flex flex-wrap gap-2">
          {station.state && <span className="rv-chip">{station.state}</span>}
          {station.railway_zone && <span className="rv-chip">Zone {station.railway_zone}</span>}
          {station.trains_calling !== undefined && <span className="rv-chip">{station.trains_calling} trains halt here (timetable)</span>}
          {station.has_coordinates ? (
            <span className="rv-chip rv-mono">
              <MapPin size={13} aria-hidden /> {station.latitude?.toFixed(4)}, {station.longitude?.toFixed(4)}
            </span>
          ) : (
            <span className="rv-chip">No coordinates in dataset</span>
          )}
        </div>
        {station.address && <p className="small text-muted-rv mt-2 mb-0">{station.address}</p>}
      </header>
      <Suspense fallback={<ListSkeleton rows={6} />}>
        <StationBoard code={station.code} />
      </Suspense>
    </>
  );
}

export default function StationPage({ params }: { params: Params }) {
  return (
    <div className="container-xxl pb-5">
      <Suspense
        fallback={
          <div className="pt-5">
            <Skeleton height={34} width="50%" className="mb-3" />
            <ListSkeleton rows={6} />
          </div>
        }
      >
        <StationDetail params={params} />
      </Suspense>
    </div>
  );
}
