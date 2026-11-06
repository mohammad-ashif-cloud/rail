import type { CellAttribution as Attribution } from '@/lib/api/types';
import { CELL_LIMITATIONS } from '@/lib/cells/cells';
import type { CellLayerStatus } from './useCellLayer';

/** Licence credit required by CC BY-SA 4.0 wherever cell data is shown (docs/opencellid-licensing.md). */
export const DEFAULT_CELL_ATTRIBUTION: Attribution = {
  text: 'Cell tower data from OpenCellID, licensed under CC BY-SA 4.0.',
  source_url: 'https://opencellid.org',
  licence: 'CC BY-SA 4.0',
  licence_url: 'https://creativecommons.org/licenses/by-sa/4.0/',
  modifications: 'RailVerse keeps only cells inside its pilot regions, drops records that fail validation and adds its own quality labels.',
};

export function CellAttribution({ attribution = DEFAULT_CELL_ATTRIBUTION, className = '' }: { attribution?: Attribution; className?: string }) {
  return (
    <p className={`small text-faint mb-0 ${className}`}>
      Cell tower data from{' '}
      <a href={attribution.source_url} target="_blank" rel="noopener">
        OpenCellID
      </a>
      , licensed under{' '}
      <a href={attribution.licence_url} target="_blank" rel="noopener license">
        {attribution.licence}
      </a>
      . {attribution.modifications}
    </p>
  );
}

export function CellLimitations({ className = '' }: { className?: string }) {
  return (
    <ul className={`small text-muted-rv mb-0 ps-3 ${className}`}>
      {CELL_LIMITATIONS.map((l) => (
        <li key={l}>{l}</li>
      ))}
    </ul>
  );
}

const STATUS_TEXT: Record<CellLayerStatus, string | null> = {
  off: null,
  zoom: 'Zoom in to a city to see cell locations.',
  loading: 'Loading cell locations…',
  ready: null,
  empty: 'No stored cell locations in this area (or for these filters).',
  error: 'Cell locations could not be loaded.',
  unavailable: 'Cell location data is not available on this server.',
};

/** One-line state of the cell layer (loading, empty, error, zoom hint). */
export function CellLayerStatusLine({ status, count, truncated, error, onRetry }: {
  status: CellLayerStatus;
  count: number;
  truncated: boolean;
  error: string | null;
  onRetry?: () => void;
}) {
  if (status === 'off') return null;
  const text =
    status === 'ready'
      ? `${count.toLocaleString('en-IN')} cell location${count === 1 ? '' : 's'} in view${truncated ? ' (best-supported shown; zoom in for all)' : ''}`
      : STATUS_TEXT[status];
  return (
    <div className="rv-cell-status small" role={status === 'error' ? 'alert' : 'status'} data-status={status}>
      {text}
      {status === 'error' && error && <span className="text-faint"> {error}</span>}
      {status === 'error' && onRetry && (
        <button type="button" className="btn btn-link btn-sm p-0 ms-2 align-baseline" onClick={onRetry}>
          Retry
        </button>
      )}
    </div>
  );
}
