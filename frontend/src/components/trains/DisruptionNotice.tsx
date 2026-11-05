'use client';

import { TriangleAlert, XCircle } from 'lucide-react';
import type { Disruption } from '@/lib/api/types';
import { formatLocalTime } from '@/lib/format';
import { formatJourneyDate } from '@/lib/journey/dates';
import { disruptionDetail, disruptionLabel, disruptionTone } from '@/lib/trains/disruptions';

/**
 * Active cancellations/diversions/reschedules for this train. Notices for the selected journey date are
 * shown prominently; notices for other dates are listed more quietly (they do not apply to this date).
 */
export function DisruptionNotice({ disruptions, date }: { disruptions: Disruption[]; date: string }) {
  const forDate = disruptions.filter((d) => d.journey_date === date);
  const other = disruptions.filter((d) => d.journey_date !== date);

  return (
    <div className="mb-3 d-flex flex-column gap-2" role="status">
      {forDate.map((d) => {
        const Icon = disruptionTone(d.primary_type) === 'danger' ? XCircle : TriangleAlert;
        return (
          <div key={`${d.number}-${d.journey_date}-${d.primary_type}`} className="rv-disruption" data-tone={disruptionTone(d.primary_type)}>
            <Icon size={16} aria-hidden className="flex-shrink-0 mt-1" />
            <div>
              <div className="fw-semibold">
                {disruptionLabel(d.primary_type)} on {formatJourneyDate(date)}
              </div>
              {disruptionDetail(d) && <div className="small">{disruptionDetail(d)}</div>}
              <div className="small text-faint">
                Reported by Indian Railways via RailRadar{d.updated_at ? ` · updated ${formatLocalTime(d.updated_at, true)} IST` : ''}
              </div>
            </div>
          </div>
        );
      })}
      {other.length > 0 && (
        <div className="small text-muted-rv">
          Other active notices for this train:{' '}
          {other
            .map((d) => `${disruptionLabel(d.primary_type).toLowerCase()} (journey of ${d.journey_date ? formatJourneyDate(d.journey_date) : 'unknown date'})`)
            .join('; ')}
          .
        </div>
      )}
    </div>
  );
}
