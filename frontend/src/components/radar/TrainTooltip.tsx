import type { LocationType, TrainCategory } from '@/lib/api/types';
import { CATEGORY_STYLES, LOCATION_LEGEND } from '@/lib/trains/categories';
import { LocationSymbol, TrainGlyph } from '@/components/ui/TrainGlyph';

export interface TrainTooltipData {
  number: string;
  name: string;
  category: TrainCategory;
  location: LocationType;
  demo: boolean;
}

/** Hover card: identity, category and position type, never speed or delay. */
export function TrainTooltip({ number, name, category, location, demo }: TrainTooltipData) {
  const style = CATEGORY_STYLES[category] ?? CATEGORY_STYLES.unknown;
  return (
    <div className="rv-train-tip">
      <div className="d-flex align-items-center gap-2">
        <TrainGlyph category={category} location={location} size={26} />
        <div className="text-truncate">
          <div className="rv-mono fw-semibold">
            {number}
            {demo && <span className="rv-train-tip-demo">DEMO</span>}
          </div>
          <div className="rv-train-tip-name text-truncate">{name}</div>
        </div>
      </div>
      <div className="rv-train-tip-row">
        <span className="rv-swatch" style={{ background: style.color }} aria-hidden />
        {style.label}
      </div>
      <div className="rv-train-tip-row">
        <LocationSymbol location={location} size={11} />
        {LOCATION_LEGEND[location]}
      </div>
    </div>
  );
}
