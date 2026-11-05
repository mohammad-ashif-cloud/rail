import type { Freshness, LocationType } from '@/lib/api/types';
import { FRESHNESS_LABELS, LOCATION_LABELS, formatAge } from '@/lib/format';

/** `passengers`: the position comes from that many passengers' shared phone GPS, not from a railway provider. */
export function LocationBadge({ type, passengers }: { type: LocationType; passengers?: number | null }) {
  if (passengers) {
    return (
      <span
        className="rv-badge"
        data-type="reported"
        title={`GPS shared by ${passengers === 1 ? 'a passenger' : `${passengers} passengers`} on this train who chose to share it. Checked against the route and timetable, but not an official report.`}
      >
        Passengers&apos; GPS · {passengers}
      </span>
    );
  }
  const { label, description } = LOCATION_LABELS[type];
  return (
    <span className="rv-badge" data-type={type} title={description}>
      {label}
    </span>
  );
}

export function FreshnessBadge({ freshness }: { freshness: Freshness }) {
  const label = FRESHNESS_LABELS[freshness.state];
  const age = freshness.age_seconds !== null ? ` · ${formatAge(freshness.age_seconds)}` : '';
  return (
    <span className="rv-badge" data-type={freshness.state} title="How recently the data source reported this information">
      {label}
      {age}
    </span>
  );
}

export function DemoBadge() {
  return (
    <span className="rv-badge" data-type="demo" title="Development demo data: not a real train position">
      DEMO
    </span>
  );
}
