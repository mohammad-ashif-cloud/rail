'use client';

import type { CellOperator, CellQuality, CellRegion, RadioType } from '@/lib/api/types';
import {
  ACQUISITIONS,
  ACQUISITION_LABELS,
  QUALITY_LABELS,
  RADIO_STYLES,
  RADIO_TYPES,
  operatorKey,
  operatorLabel,
  type CellFilters,
} from '@/lib/cells/cells';

const QUALITIES: CellQuality[] = ['high', 'medium', 'low', 'unknown'];

function toggle<T>(list: T[], item: T): T[] {
  return list.includes(item) ? list.filter((x) => x !== item) : [...list, item];
}

/** Radio technology, operator (MCC/MNC), source, region and quality filters. Empty selections mean "all". */
export function CellFilterControls({
  filters,
  onChange,
  operators,
  radios = RADIO_TYPES.slice(0, 4),
  showQuality = true,
  showSources = false,
  regions = null,
}: {
  filters: CellFilters;
  onChange: (filters: CellFilters) => void;
  operators: CellOperator[] | null;
  /** Technologies offered; defaults to GSM/UMTS/LTE/NR. */
  radios?: readonly RadioType[];
  showQuality?: boolean;
  showSources?: boolean;
  /** Region choices; hidden when null or a single region. */
  regions?: CellRegion[] | null;
}) {
  const sources = filters.sources ?? [];
  return (
    <div className="rv-cell-filters">
      <fieldset className="mb-2">
        <legend className="rv-stat-label mb-1">Radio technology</legend>
        <div className="d-flex flex-wrap gap-1">
          {radios.map((r) => {
            const on = filters.radios.includes(r);
            return (
              <button
                key={r}
                type="button"
                className="rv-chip"
                aria-pressed={on}
                onClick={() => onChange({ ...filters, radios: toggle(filters.radios, r) })}
              >
                <span className="rv-legend-dot" style={{ background: RADIO_STYLES[r].color }} aria-hidden />
                {RADIO_STYLES[r].label}
              </button>
            );
          })}
        </div>
      </fieldset>
      <label className="d-block mb-2">
        <span className="rv-stat-label d-block mb-1">Operator (MCC/MNC)</span>
        <select
          className="form-select form-select-sm"
          value={filters.operator ?? ''}
          onChange={(e) => onChange({ ...filters, operator: e.target.value || null })}
          disabled={operators === null}
        >
          <option value="">All operators</option>
          {(operators ?? []).map((o) => (
            <option key={operatorKey(o.mcc, o.mnc)} value={operatorKey(o.mcc, o.mnc)}>
              {operatorLabel(o)} ({o.count.toLocaleString('en-IN')})
            </option>
          ))}
        </select>
      </label>
      {regions && regions.length > 1 && (
        <label className="d-block mb-2">
          <span className="rv-stat-label d-block mb-1">Region</span>
          <select className="form-select form-select-sm" value={filters.region ?? ''} onChange={(e) => onChange({ ...filters, region: e.target.value || null })}>
            <option value="">All regions</option>
            {regions.map((r) => (
              <option key={r.code} value={r.code}>
                {r.name}
              </option>
            ))}
          </select>
        </label>
      )}
      {showSources && (
        <fieldset className="mb-2">
          <legend className="rv-stat-label mb-1">Source</legend>
          <div className="d-flex flex-wrap gap-1">
            {ACQUISITIONS.map((a) => {
              const on = sources.includes(a);
              return (
                <button
                  key={a}
                  type="button"
                  className="rv-chip"
                  aria-pressed={on}
                  title={ACQUISITION_LABELS[a].description}
                  onClick={() => onChange({ ...filters, sources: toggle(sources, a) })}
                >
                  {ACQUISITION_LABELS[a].label}
                </button>
              );
            })}
          </div>
        </fieldset>
      )}
      {showQuality && (
        <fieldset>
          <legend className="rv-stat-label mb-1">Quality (RailVerse label)</legend>
          <div className="d-flex flex-wrap gap-1">
            {QUALITIES.map((q) => {
              const on = filters.qualities.includes(q);
              return (
                <button
                  key={q}
                  type="button"
                  className="rv-chip"
                  aria-pressed={on}
                  title={QUALITY_LABELS[q].description}
                  onClick={() => onChange({ ...filters, qualities: toggle(filters.qualities, q) })}
                >
                  {QUALITY_LABELS[q].label}
                </button>
              );
            })}
          </div>
        </fieldset>
      )}
    </div>
  );
}
