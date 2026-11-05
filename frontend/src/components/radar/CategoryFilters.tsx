'use client';

import { useMemo } from 'react';
import type { RadarTrain } from '@/lib/api/types';
import { CATEGORY_FILTERS, countByFilter } from '@/lib/trains/categories';
import { useRadarStore } from '@/store/radarStore';
import { TrainGlyph } from '@/components/ui/TrainGlyph';

/** Multi-select category filter. Counts are the trains actually in the current radar data. */
export function CategoryFilters({ trains }: { trains: RadarTrain[] }) {
  const selected = useRadarStore((s) => s.categories);
  const toggle = useRadarStore((s) => s.toggleCategory);
  const clear = useRadarStore((s) => s.clearCategories);
  const counts = useMemo(() => countByFilter(trains), [trains]);

  return (
    <section aria-label="Train categories">
      <div className="d-flex align-items-center justify-content-between mb-2">
        <span className="rv-stat-label" id="rv-cat-heading">
          Train category
        </span>
        {selected.length > 0 && (
          <button type="button" className="rv-link-btn" onClick={clear}>
            Clear ({selected.length})
          </button>
        )}
      </div>
      <div className="rv-cat-chips" role="group" aria-labelledby="rv-cat-heading">
        <button type="button" className="rv-cat-chip" aria-pressed={selected.length === 0} onClick={clear}>
          All trains <span className="rv-cat-count">{trains.length}</span>
        </button>
        {CATEGORY_FILTERS.map((f) => {
          const on = selected.includes(f.key);
          return (
            <button
              key={f.key}
              type="button"
              className="rv-cat-chip"
              aria-pressed={on}
              data-empty={counts[f.key] === 0 || undefined}
              style={{ ['--rv-cat' as string]: f.color }}
              onClick={() => toggle(f.key)}
              title={`${f.label}: ${counts[f.key]} in current data`}
            >
              <TrainGlyph category={f.categories[f.categories.length - 1]} location={null} size={16} />
              {f.label}
              <span className="rv-cat-count">{counts[f.key]}</span>
            </button>
          );
        })}
      </div>
    </section>
  );
}
