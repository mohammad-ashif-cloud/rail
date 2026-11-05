'use client';

import Link from 'next/link';
import { useMemo } from 'react';
import { ArrowRight, Radio, Warehouse, X } from 'lucide-react';
import type { RadarNetwork, RadarOverview, RadarTrain, RadarTrainsResponse, TrainRouteResponse } from '@/lib/api/types';
import { formatDelay, formatLocalTime, formatNumber, RUNNING_STATUS_LABELS } from '@/lib/format';
import { useRadarStore } from '@/store/radarStore';
import { Banner } from '@/components/ui/Banner';
import { DemoBadge, FreshnessBadge, LocationBadge } from '@/components/ui/Badges';
import { Skeleton } from '@/components/ui/Skeleton';
import { TrainGlyph } from '@/components/ui/TrainGlyph';
import { CATEGORY_BASIS_LABELS, CATEGORY_STYLES, categoryOf } from '@/lib/trains/categories';
import { CategoryFilters } from './CategoryFilters';

type Load<T> = { data: T | null; error: string | null; loading: boolean };

interface Props {
  overview: Load<RadarOverview>;
  network: Load<RadarNetwork>;
  trains: Load<RadarTrainsResponse>;
  /** Trains after the category filter (what the map shows). */
  visible: RadarTrain[];
  refreshedAt: Date | null;
  route: TrainRouteResponse | null;
  webgl: boolean | null;
  /** Basemap tiles could not be loaded (map view only). */
  basemapFailed?: boolean;
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <div className="rv-stat-label">{label}</div>
      <div className="rv-stat-value rv-mono">{value}</div>
    </div>
  );
}

export function RadarPanel({ overview, network, trains, visible, refreshedAt, route, webgl, basemapFailed = false }: Props) {
  const { selectedTrain, selectedStation, selectTrain, selectStation, focusOn } = useRadarStore();

  const meta = trains.data?.meta;
  const list = useMemo(() => trains.data?.data ?? [], [trains.data]);
  const selected = list.find((t) => t.train_number === selectedTrain) ?? null;
  const station = useMemo(() => {
    if (!selectedStation || !network.data) return null;
    const row = network.data.stations.find((s) => s[0] === selectedStation);
    return row ? { code: row[0], name: row[1], lat: row[2], lng: row[3] } : null;
  }, [selectedStation, network.data]);

  const liveAvailable = overview.data?.live_provider_available ?? meta?.live_provider_available ?? false;

  return (
    <aside className="rv-radar-panel rv-glass" aria-label="Radar details">
      <div className="px-3 pt-3 pb-2 rv-divider" style={{ borderTop: 0, borderBottom: '1px solid var(--rv-border)' }}>
        <div className="d-flex align-items-center justify-content-between">
          <h1 className="h5 mb-0 d-flex align-items-center gap-2">
            <Radio size={18} className="text-info" aria-hidden /> Live Radar
          </h1>
          <span className={`rv-badge ${liveAvailable ? '' : 'rv-badge-plain'}`} data-type={liveAvailable ? 'reported' : 'neutral'}>
            {liveAvailable ? 'Live provider connected' : 'No live provider'}
          </span>
        </div>
        <div className="small text-faint mt-1" aria-live="polite">
          {refreshedAt ? `Positions checked ${formatLocalTime(refreshedAt.toISOString())} IST · refreshes every 30 s` : 'Checking for positions…'}
        </div>
      </div>

      <div className="rv-radar-panel-body d-flex flex-column gap-3">
        {meta?.has_demo_data && (
          <Banner tone="demo">
            <strong>Demo data.</strong> Train markers come from the development demo provider: timetable projections, not real
            positions.
          </Banner>
        )}
        {!liveAvailable && !meta?.has_demo_data && (
          <Banner tone="info">
            Live positions need a licensed railway data provider, and none is configured. The map shows the network and stations
            from the open timetable dataset only.
          </Banner>
        )}
        {webgl === false && <Banner tone="warn">WebGL is unavailable in this browser, so a simplified 2D map is shown.</Banner>}
        {basemapFailed && (
          <Banner tone="warn">
            Map tiles could not be loaded. Stations, connections and trains are still shown on a plain background.
          </Banner>
        )}
        {(network.error || trains.error || overview.error) && (
          <Banner tone="warn">{network.error ?? trains.error ?? overview.error}</Banner>
        )}

        {selected && (
          <section
            className="rv-card rv-card-tight rv-selected-train"
            aria-label="Selected train"
            style={{ ['--rv-cat' as string]: CATEGORY_STYLES[categoryOf(selected)].color }}
          >
            <div className="d-flex justify-content-between align-items-start gap-2">
              <div className="d-flex align-items-center gap-2 min-w-0">
                <TrainGlyph category={categoryOf(selected)} location={selected.location_type} selected size={40} />
                <div className="min-w-0">
                  <div className="rv-mono small text-info">{selected.train_number}</div>
                  <div className="fw-semibold text-truncate">{selected.name}</div>
                </div>
              </div>
              <button type="button" className="btn btn-sm btn-rv-ghost" aria-label="Clear selection" onClick={() => selectTrain(null)}>
                <X size={14} />
              </button>
            </div>
            <div className="d-flex flex-wrap gap-2 my-2">
              <span className="rv-badge rv-cat-badge" title={CATEGORY_BASIS_LABELS[selected.category_basis ?? 'none']}>
                {CATEGORY_STYLES[categoryOf(selected)].label}
              </span>
              <LocationBadge type={selected.location_type} passengers={selected.passenger_count} />
              <FreshnessBadge freshness={selected.freshness} />
              {selected.is_demo && <DemoBadge />}
            </div>
            {!visible.some((t) => t.train_number === selected.train_number) && (
              <p className="small text-faint mb-2">Hidden on the map by the category filter.</p>
            )}
            <dl className="row small mb-2 g-1">
              <dt className="col-5 text-faint fw-normal">Status</dt>
              <dd className="col-7 mb-0">{RUNNING_STATUS_LABELS[selected.running_status]}</dd>
              <dt className="col-5 text-faint fw-normal">Delay</dt>
              <dd className="col-7 mb-0">{formatDelay(selected.delay_minutes)}</dd>
              <dt className="col-5 text-faint fw-normal">Speed</dt>
              <dd className="col-7 mb-0">{selected.speed_kmh !== null ? `${selected.speed_kmh} km/h` : 'Not reported'}</dd>
              <dt className="col-5 text-faint fw-normal">Next station</dt>
              <dd className="col-7 mb-0">
                {selected.next_station_code
                  ? `${selected.next_station_name ?? selected.next_station_code} (${selected.next_station_code})`
                  : '—'}
              </dd>
              {selected.next_scheduled_arrival && (
                <>
                  <dt className="col-5 text-faint fw-normal">Scheduled</dt>
                  <dd className="col-7 mb-0" title="Provider's current timetable">
                    {formatLocalTime(selected.next_scheduled_arrival)} IST
                  </dd>
                </>
              )}
              {selected.next_expected_arrival && (
                <>
                  <dt className="col-5 text-faint fw-normal">Expected</dt>
                  <dd className="col-7 mb-0" title="Scheduled time plus the delay reported by the provider">
                    {formatLocalTime(selected.next_expected_arrival)} IST
                  </dd>
                </>
              )}
              <dt className="col-5 text-faint fw-normal">Data</dt>
              <dd className="col-7 mb-0">{selected.is_demo ? 'Demo (development only)' : selected.position_basis === 'passengers' ? `Passengers' GPS (${selected.passenger_count ?? 1} ${selected.passenger_count === 1 ? 'phone' : 'phones'})` : selected.provider_key ? 'Live running data' : 'Timetable'}</dd>
              <dt className="col-5 text-faint fw-normal">Last report</dt>
              <dd className="col-7 mb-0">
                {selected.last_reported_at ? `${formatLocalTime(selected.last_reported_at)} IST` : 'Not reported'}
              </dd>
              <dt className="col-5 text-faint fw-normal">Route points</dt>
              <dd className="col-7 mb-0">{route ? `${route.stops.filter((s) => s.station?.latitude !== null).length} mapped` : '…'}</dd>
            </dl>
            <p className="small text-faint mb-2">{CATEGORY_BASIS_LABELS[selected.category_basis ?? 'none']}.</p>
            <Link href={`/trains/${selected.train_number}`} className="btn btn-sm btn-rv w-100">
              Journey details <ArrowRight size={14} />
            </Link>
          </section>
        )}

        {station && (
          <section className="rv-card rv-card-tight" aria-label="Selected station">
            <div className="d-flex justify-content-between align-items-start gap-2">
              <div>
                <div className="rv-mono small text-info">{station.code}</div>
                <div className="fw-semibold">{station.name}</div>
              </div>
              <button type="button" className="btn btn-sm btn-rv-ghost" aria-label="Clear selection" onClick={() => selectStation(null)}>
                <X size={14} />
              </button>
            </div>
            <div className="small text-faint my-2 rv-mono">
              {station.lat.toFixed(4)}, {station.lng.toFixed(4)}
            </div>
            <Link href={`/stations/${station.code}`} className="btn btn-sm btn-rv w-100">
              Station timetable <ArrowRight size={14} />
            </Link>
          </section>
        )}

        <section aria-label="Network">
          {overview.loading ? (
            <div className="d-flex gap-3">
              <Skeleton height={40} />
              <Skeleton height={40} />
            </div>
          ) : overview.data ? (
            <>
              <div className="d-grid gap-3" style={{ gridTemplateColumns: '1fr 1fr' }}>
                <Stat label="Stations mapped" value={formatNumber(overview.data.network.stations_with_coordinates)} />
                <Stat label="Trains in dataset" value={formatNumber(overview.data.network.trains)} />
                <Stat label="Connections" value={network.data ? formatNumber(network.data.edges.length) : '…'} />
                <Stat label="Tracked now" value={formatNumber(meta?.count ?? 0)} />
              </div>
              {!overview.data.dataset.imported && (
                <div className="mt-2">
                  <Banner tone="warn">The open railway dataset has not been imported yet.</Banner>
                </div>
              )}
              <p className="small text-faint mt-2 mb-0">
                Network: {overview.data.dataset.name} ({overview.data.dataset.license}, {overview.data.dataset.collected}).
              </p>
            </>
          ) : null}
        </section>

        {list.length > 0 && <CategoryFilters trains={list} />}

        <section aria-label="Tracked trains">
          <div className="rv-stat-label mb-2">
            Tracked journeys ({visible.length === list.length ? list.length : `${visible.length} of ${list.length}`})
          </div>
          {trains.loading ? (
            <Skeleton height={60} />
          ) : list.length === 0 ? (
            <p className="small text-muted-rv mb-0">
              No provider-reported positions in the last {meta?.window_minutes ?? 180} minutes. Search for a train to see its timetable
              and journey details.
            </p>
          ) : visible.length === 0 ? (
            <p className="small text-muted-rv mb-0">No tracked trains in the selected categories.</p>
          ) : (
            <ul className="list-unstyled mb-0 d-flex flex-column gap-1">
              {visible.slice(0, 60).map((t) => (
                <li key={`${t.train_number}-${t.journey_date}`}>
                  <button
                    type="button"
                    className="rv-search-item w-100 border-0 bg-transparent text-start"
                    aria-pressed={t.train_number === selectedTrain}
                    onClick={() => {
                      selectTrain(t.train_number);
                      focusOn(t.latitude, t.longitude, 1.8);
                    }}
                  >
                    <TrainGlyph
                      category={categoryOf(t)}
                      location={t.location_type}
                      size={22}
                      className="flex-shrink-0"
                      title={`${CATEGORY_STYLES[categoryOf(t)].label}`}
                    />
                    <span className="text-truncate flex-grow-1">
                      <span className="rv-mono">{t.train_number}</span> {t.name}
                    </span>
                    {t.is_demo ? <DemoBadge /> : <LocationBadge type={t.location_type} passengers={t.passenger_count} />}
                  </button>
                </li>
              ))}
            </ul>
          )}
          {visible.length > 60 && (
            <p className="small text-faint mt-2 mb-0">Showing 60 of {visible.length}. Use the map or search for others.</p>
          )}
        </section>

        <div className="small text-faint d-flex align-items-center gap-2">
          <Warehouse size={13} aria-hidden /> Click a station or train on the map for details.
        </div>
      </div>
    </aside>
  );
}
