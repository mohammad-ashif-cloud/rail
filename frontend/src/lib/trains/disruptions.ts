import type { Disruption } from '@/lib/api/types';

/** Labels for RailRadar exception types (seen: CANCELLED, PARTIALLY_CANCELLED, DIVERTED, RESCHEDULED, MULTIPLE). */
export const DISRUPTION_LABELS: Record<string, string> = {
  CANCELLED: 'Cancelled',
  PARTIALLY_CANCELLED: 'Partially cancelled',
  DIVERTED: 'Diverted',
  RESCHEDULED: 'Rescheduled',
  MULTIPLE: 'Several changes',
};

export function disruptionLabel(type: string | null): string {
  return (type && DISRUPTION_LABELS[type]) ?? 'Service change';
}

/** Severity for styling: cancellations first. */
export function disruptionTone(type: string | null): 'danger' | 'warn' {
  return type === 'CANCELLED' || type === 'PARTIALLY_CANCELLED' ? 'danger' : 'warn';
}

/** One plain sentence with the specifics the provider reported. */
export function disruptionDetail(d: Disruption): string | null {
  if (d.rescheduled) {
    const r = d.rescheduled;
    const at = r.station?.name ?? r.station?.code;
    const when = [r.new_departure_time, r.new_departure_date].filter(Boolean).join(' on ');
    return `New departure${at ? ` from ${at}` : ''}${when ? ` ${when}` : ''}${r.delay_minutes ? ` (${r.delay_minutes} min later)` : ''}.`;
  }
  if (d.partially_cancelled) {
    const p = d.partially_cancelled;
    if (p.short_originated && p.new_station) return `Starts from ${p.new_station} instead of ${p.cancelled_from ?? 'its origin'}.`;
    if (p.short_terminated && p.new_station) return `Ends at ${p.new_station} instead of ${p.cancelled_to ?? 'its destination'}.`;
    if (p.cancelled_from && p.cancelled_to) return `Cancelled between ${p.cancelled_from} and ${p.cancelled_to}.`;
  }
  if (d.diverted) {
    const v = d.diverted;
    const between = v.from && v.to ? ` between ${v.from.name ?? v.from.code} and ${v.to.name ?? v.to.code}` : '';
    const skipped = v.skipped_station_codes.length > 0 ? ` Skips ${v.skipped_station_codes.join(', ')}.` : '';
    return `Diverted${between}.${skipped}`;
  }
  return d.message;
}
