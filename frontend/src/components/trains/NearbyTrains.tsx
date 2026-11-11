'use client';

import Link from 'next/link';
import { useState, type ReactNode } from 'react';
import { ArrowDown, ArrowLeftRight, ArrowUp, ChevronDown, CircleHelp, RefreshCw } from 'lucide-react';
import type { NearbyTrain, NearbyTrainsResponse } from '@/lib/api/types';
import { formatLocalTime } from '@/lib/format';
import { UNKNOWN_REASONS, distanceText, groupNearby, positionText, relativeLabel, type RelativeFilter, type SourceFilter } from '@/lib/trains/nearby';
import { DemoBadge, LocationBadge } from '@/components/ui/Badges';
import { Skeleton } from '@/components/ui/Skeleton';
import { CardTitle, useCardCollapse } from '@/components/ui/CollapsibleCard';

export type NearbyState =
  | { state: 'idle' | 'loading'; data: null; error: null }
  | { state: 'done'; data: NearbyTrainsResponse; error: null }
  | { state: 'error'; data: null; error: string };

const RELATIVE_FILTERS: { value: RelativeFilter; label: string }[] = [
  { value: 'all', label: 'All trains' },
  { value: 'ahead', label: 'Ahead' },
  { value: 'behind', label: 'Behind' },
  { value: 'opposite', label: 'Opposite direction' },
];
const SOURCE_FILTERS: { value: SourceFilter; label: string }[] = [
  { value: 'all', label: 'Any source' },
  { value: 'reported', label: 'Reported only' },
  { value: 'estimated', label: 'Estimated' },
  { value: 'scheduled', label: 'Timetable projections' },
];

/** Filter chips shared by the map and the list. */
export function NearbyFilters({
  relative,
  source,
  onRelative,
  onSource,
}: {
  relative: RelativeFilter;
  source: SourceFilter;
  onRelative: (v: RelativeFilter) => void;
  onSource: (v: SourceFilter) => void;
}) {
  return (
    <div className="rv-nearby-filters">
      <div role="group" aria-label="Show trains">
        {RELATIVE_FILTERS.map((f) => (
          <button key={f.value} type="button" className="rv-chip" aria-pressed={relative === f.value} onClick={() => onRelative(f.value)}>
            {f.label}
          </button>
        ))}
      </div>
      <label className="d-inline-flex align-items-center gap-2 small text-muted-rv">
        Position source
        <select className="form-select form-select-sm w-auto" value={source} onChange={(e) => onSource(e.target.value as SourceFilter)}>
          {SOURCE_FILTERS.map((f) => (
            <option key={f.value} value={f.value}>
              {f.label}
            </option>
          ))}
        </select>
      </label>
    </div>
  );
}

/** Map legend for the other-train markers: shape and fill, not colour alone. */
export function NearbyLegend() {
  return (
    <ul className="rv-nearby-legend small text-muted-rv" aria-label="Other trains legend">
      <li data-rel="ahead">▲ Ahead</li>
      <li data-rel="behind">▼ Behind</li>
      <li data-rel="opposite">◆ Opposite direction</li>
      <li data-rel="hollow">Hollow = timetable projection (not live)</li>
    </ul>
  );
}

const GROUPS = [
  { key: 'ahead', title: 'Ahead of this train', icon: ArrowUp },
  { key: 'behind', title: 'Behind this train', icon: ArrowDown },
  { key: 'opposite', title: 'Opposite direction', icon: ArrowLeftRight },
] as const;

/**
 * Other trains on this train's route, grouped by where they are relative to it. Every entry says where its
 * position comes from; timetable projections are never presented as live.
 */
export function NearbyTrains({ state, filtered, onRefresh }: { state: NearbyState; filtered: NearbyTrain[]; onRefresh: () => void }) {
  // All groups start collapsed; the headers show the counts.
  const [open, setOpen] = useState<Set<string>>(() => new Set());
  const toggle = (id: string) =>
    setOpen((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  const data = state.state === 'done' ? state.data : null;
  const groups = groupNearby(filtered);
  const card = useCardCollapse(false);

  return (
    <section className="rv-card" aria-label="Nearby trains on this route" {...card.cardProps}>
      <div className="rv-card-head d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <CardTitle open={card.open} onToggle={card.toggle}>
          Nearby trains on this route
        </CardTitle>
        <button type="button" className="btn btn-sm btn-rv-ghost" onClick={onRefresh} disabled={state.state === 'loading'} aria-label="Refresh nearby trains">
          <RefreshCw size={14} className={state.state === 'loading' ? 'rv-spin' : undefined} aria-hidden />
        </button>
      </div>

      {state.state === 'loading' && <Skeleton height={90} />}
      {state.state === 'error' && <p className="small text-warning mb-0">{state.error}</p>}
      {data && data.meta.status !== 'ok' && data.meta.message && <p className="small text-muted-rv mb-0">{data.meta.message}</p>}

      {data && data.meta.status !== 'not_current' && (
        <>
          {data.nearby_trains.length === 0 ? (
            <p className="small text-muted-rv mb-0">No other train in the timetable shares a meaningful part of this route.</p>
          ) : filtered.length === 0 ? (
            <p className="small text-muted-rv mb-0">No trains match these filters.</p>
          ) : (
            <div className="d-flex flex-column gap-2">
              {GROUPS.map(({ key, title, icon: Icon }) => (
                <NearbyGroup key={key} id={key} title={title} icon={<Icon size={14} aria-hidden />} trains={groups[key]} open={open.has(key)} onToggle={toggle} />
              ))}
              {groups.unknown.length > 0 && (
                <NearbyGroup
                  id="unknown"
                  title="Position unavailable"
                  icon={<CircleHelp size={14} aria-hidden />}
                  trains={groups.unknown}
                  open={open.has('unknown')}
                  onToggle={toggle}
                />
              )}
            </div>
          )}
          <ul className="small text-faint mt-3 mb-0 ps-3">
            {data.meta.notes.map((n) => (
              <li key={n}>{n}</li>
            ))}
            <li>
              {data.meta.matching_trains} train{data.meta.matching_trains === 1 ? '' : 's'} share part of this route
              {data.meta.matching_trains > data.nearby_trains.length ? `; the ${data.nearby_trains.length} most relevant are shown` : ''}. Updated{' '}
              {formatLocalTime(data.meta.generated_at, true)} IST.
            </li>
          </ul>
        </>
      )}
    </section>
  );
}

/** One collapsible group card: a header button with the count, and the trains when open. */
function NearbyGroup({
  id,
  title,
  icon,
  trains,
  open,
  onToggle,
}: {
  id: string;
  title: string;
  icon: ReactNode;
  trains: NearbyTrain[];
  open: boolean;
  onToggle: (id: string) => void;
}) {
  const empty = trains.length === 0;
  return (
    <div className="rv-nearby-group" data-group={id} data-open={open || undefined}>
      <button
        type="button"
        className="rv-nearby-group-head"
        aria-expanded={open}
        aria-controls={`nearby-group-${id}`}
        aria-label={`${title}, ${trains.length} ${trains.length === 1 ? 'train' : 'trains'}`}
        onClick={() => onToggle(id)}
        disabled={empty}
      >
        {icon}
        <span className="fw-semibold">{title}</span>
        <span className="rv-nearby-count">{trains.length}</span>
        {!empty && <ChevronDown size={16} aria-hidden className="rv-nearby-chevron ms-auto" />}
      </button>
      {open && !empty && (
        <ul id={`nearby-group-${id}`} className="rv-nearby-list rv-nearby-group-body">
          {trains.map((t) => (
            <NearbyItem key={`${t.number}-${t.journey_date ?? 'none'}`} train={t} />
          ))}
        </ul>
      )}
    </div>
  );
}

function NearbyItem({ train: t }: { train: NearbyTrain }) {
  const p = t.position;
  const distance = distanceText(t);
  return (
    <li data-rel={t.relative_position}>
      <div className="d-flex flex-wrap justify-content-between gap-1">
        <Link href={`/trains/${t.number}`} className="text-decoration-none">
          <span className="rv-mono text-info me-1">{t.number}</span>
          <span className="text-body">{t.name}</span>
        </Link>
        <span className="small text-muted-rv">{relativeLabel(t)}</span>
      </div>
      <div className="small text-muted-rv">
        {t.from?.code ?? '—'} → {t.to?.code ?? '—'} · {positionText(t)}
        {p?.uncertainty_km ? ` (within about ${Math.round(p.uncertainty_km)} km)` : ''}
      </div>
      <div className="d-flex flex-wrap align-items-center gap-1 mt-1">
        {p && <LocationBadge type={p.source} />}
        {p?.is_demo && <DemoBadge />}
        <span className="small text-faint">
          {p?.updated_at ? `Updated ${formatLocalTime(p.updated_at, true)} IST` : p ? 'Timetable projection, not live' : (t.unknown_reason && UNKNOWN_REASONS[t.unknown_reason]) ?? ''}
        </span>
      </div>
      {distance && <div className="small mt-1">{distance}</div>}
      {p && t.comparison_basis !== 'provider' && t.relative_position !== 'unknown' && (
        <div className="small text-faint">
          {t.comparison_basis === 'timetable' ? 'Placed by timetable positions only.' : 'Positions from different sources: no verified distance.'}
        </div>
      )}
      <div className="small text-faint">
        Shares {t.shared_route.start_station?.code ?? '?'}–{t.shared_route.end_station?.code ?? '?'} · {Math.round(t.shared_route.shared_km)} km (
        {Math.round(t.shared_route.overlap_percent)}% of this route){t.shared_route.segments > 1 ? ` in ${t.shared_route.segments} sections` : ''}
      </div>
    </li>
  );
}
