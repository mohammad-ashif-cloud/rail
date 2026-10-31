import type { Freshness, LocationType } from '@/lib/api/types';
import { FRESHNESS_LABELS, LOCATION_LABELS, formatAge } from '@/lib/format';

export function LocationBadge({ type }: { type: LocationType }) {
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
