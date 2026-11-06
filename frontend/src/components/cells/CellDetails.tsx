import { TriangleAlert, X } from 'lucide-react';
import type { CellLocation } from '@/lib/api/types';
import { ACQUISITION_LABELS, QUALITY_LABELS, RADIO_STYLES, formatRange, formatSourceDate, isCoarse, operatorLabel } from '@/lib/cells/cells';

function formatRetrieved(iso: string | null): string {
  if (!iso) return 'Not recorded';
  return new Date(iso).toLocaleString('en-IN', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Kolkata' }) + ' IST';
}

/** Everything stored about one cell, worded so none of it reads as a live connection or a mast. */
export function CellDetails({ cell, onClose }: { cell: CellLocation; onClose?: () => void }) {
  const radio = RADIO_STYLES[cell.radio_type];
  const coarse = isCoarse(cell);
  const isExport = cell.acquisition_method === 'export';
  const rows: [string, string][] = [
    ['Network (MCC/MNC)', operatorLabel(cell) + (cell.operator ? ` (${cell.mcc}/${cell.mnc})` : '')],
    [cell.area_code_type, String(cell.area_code)],
    ['Cell ID', String(cell.cell_id)],
    ...(cell.unit !== null ? [[cell.unit_type ?? 'Unit', String(cell.unit)] as [string, string]] : []),
    [
      coarse ? 'Approximate location (rounded)' : 'Estimated location',
      `${cell.latitude.toFixed(coarse ? 2 : 5)}, ${cell.longitude.toFixed(coarse ? 2 : 5)}` +
        (cell.coordinate_uncertainty_m ? ` (± about ${cell.coordinate_uncertainty_m} m)` : ''),
    ],
    ['Estimated range', cell.estimated_range_m === null ? 'Not reported' : `${formatRange(cell.estimated_range_m)} (approximate)`],
    ['Supporting measurements', cell.sample_count === null ? 'Not reported' : cell.sample_count.toLocaleString('en-IN')],
    ['Last seen by the database', isExport ? formatSourceDate(cell.source_updated_at) : 'Not provided for this record'],
    ...(isExport ? [] : [['Retrieved', formatRetrieved(cell.source_retrieved_at)] as [string, string]]),
    ['Quality (RailVerse label)', QUALITY_LABELS[cell.quality].label],
  ];
  if (cell.distance_km !== undefined) rows.push(['Distance', `${cell.distance_km.toFixed(2)} km${coarse ? ' (to the rounded point)' : ''}`]);

  return (
    <div className="rv-cell-details" aria-label={`Cell ${cell.cell_id}`}>
      <div className="d-flex align-items-center gap-2 mb-2 flex-wrap">
        <span className="rv-legend-dot" style={{ background: radio.color }} aria-hidden />
        <strong className="text-body">{radio.label} cell</strong>
        <span className="rv-chip py-0" data-quality={cell.quality}>
          {QUALITY_LABELS[cell.quality].label}
        </span>
        <span className="rv-chip py-0" data-source={cell.acquisition_method} title={ACQUISITION_LABELS[cell.acquisition_method].description}>
          {ACQUISITION_LABELS[cell.acquisition_method].label}
        </span>
        {onClose && (
          <button type="button" className="btn btn-sm btn-link text-muted-rv ms-auto p-0" onClick={onClose} aria-label="Close cell details">
            <X size={16} />
          </button>
        )}
      </div>
      {coarse && (
        <p className="rv-cell-warning small mb-2" role="note">
          <TriangleAlert size={14} aria-hidden /> Coordinates rounded to about 1 km by the data source. This is an approximate area, not a tower site, and
          says nothing about distance to a railway track.
        </p>
      )}
      <dl className="rv-cell-dl mb-2">
        {rows.map(([k, v]) => (
          <div key={k}>
            <dt>{k}</dt>
            <dd className="rv-mono">{v}</dd>
          </div>
        ))}
      </dl>
      <p className="small text-faint mb-0">
        Estimated cell location, not necessarily a mast. The dashed ring is the approximate estimated range, not guaranteed coverage. This does not
        show which cell any train or phone is using.
      </p>
    </div>
  );
}

/** Several cells at one point (common with rounded coordinates): pick one. */
export function CellStack({ cells, onPick, onClose }: { cells: CellLocation[]; onPick: (cell: CellLocation) => void; onClose: () => void }) {
  const coarse = cells.some(isCoarse);
  return (
    <div className="rv-cell-details" aria-label="Cells at this point">
      <div className="d-flex align-items-center mb-2">
        <strong className="text-body">{cells.length} cells at this point</strong>
        <button type="button" className="btn btn-sm btn-link text-muted-rv ms-auto p-0" onClick={onClose} aria-label="Close cell list">
          <X size={16} />
        </button>
      </div>
      {coarse && <p className="small text-faint mb-2">Their coordinates were rounded by the source, so they share one approximate point.</p>}
      <ul className="list-unstyled d-grid gap-1 mb-0">
        {cells.map((c) => (
          <li key={c.id}>
            <button type="button" className="rv-cell-result small" onClick={() => onPick(c)}>
              <span className="rv-legend-dot me-1" style={{ background: RADIO_STYLES[c.radio_type].color }} aria-hidden />
              <span className="rv-mono">
                {c.radio_type} {c.cell_id}
              </span>{' '}
              <span className="text-muted-rv">· {operatorLabel(c)}</span>
            </button>
          </li>
        ))}
      </ul>
    </div>
  );
}
