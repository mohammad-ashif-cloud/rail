import type { CellAcquisition, CellLocation, CellQuality, RadioType } from '@/lib/api/types';

/**
 * Cell-location presentation: one place for radio colours, quality wording and the limits every view must state.
 * These are estimated cell positions from a community database, never live connections or mast positions.
 */
export const RADIO_TYPES: readonly RadioType[] = ['GSM', 'UMTS', 'LTE', 'NR', 'NBIOT', 'CDMA'];

export const RADIO_STYLES: Record<RadioType, { color: string; label: string }> = {
  GSM: { color: '#f472b6', label: 'GSM (2G)' },
  UMTS: { color: '#a78bfa', label: 'UMTS (3G)' },
  LTE: { color: '#34d399', label: 'LTE (4G)' },
  NR: { color: '#fb923c', label: 'NR (5G)' },
  NBIOT: { color: '#facc15', label: 'NB-IoT' },
  CDMA: { color: '#94a3b8', label: 'CDMA' },
};

export const QUALITY_LABELS: Record<CellQuality, { label: string; description: string }> = {
  high: { label: 'High', description: 'Many supporting measurements and a modest estimated range.' },
  medium: { label: 'Medium', description: 'Valid location with limited supporting measurements.' },
  low: { label: 'Low', description: 'Few measurements or a very large estimated range.' },
  unknown: { label: 'Unknown', description: 'Not enough information to judge.' },
};

/** How a record was obtained. Kinds of data, not provider names (owner rule; the licence credit names the source). */
export const ACQUISITION_LABELS: Record<CellAcquisition, { label: string; description: string }> = {
  export: { label: 'Bulk export', description: 'From a downloaded dataset export, coordinates as delivered.' },
  area_api: { label: 'Area search', description: 'Collected by area search; the source rounds coordinates (about 1 km in India).' },
  cell_api: { label: 'Single lookup', description: 'Looked up individually; the source rounds coordinates (about 1 km in India).' },
};

export const ACQUISITIONS: readonly CellAcquisition[] = ['export', 'area_api', 'cell_api'];

/** Coordinates rounded by the source to about 1 km: an approximate area, never a tower site. */
export function isCoarse(cell: Pick<CellLocation, 'coordinate_precision'>): boolean {
  return cell.coordinate_precision === 'coarse_api_estimate';
}

/** Map layers only fetch cells at city zoom; below it the layer asks the user to zoom in. */
export const CELL_MIN_ZOOM = 9;

export const CELL_LIMITATIONS = [
  'A cell location is an estimate from crowd-sourced measurements, not necessarily where a mast stands.',
  'One site can host several cells, and one cell can cover a large area.',
  'The range is an estimate, not guaranteed coverage.',
  'These records do not show which cell a train or phone is connected to, and are not live train positions.',
  'The last update is when the database last saw the cell; it does not prove the cell is on air today.',
  'Completeness varies by area and operator. A missing cell does not mean there is no mobile service.',
] as const;

/** Operator name only from a verified mapping; otherwise the network codes. */
export function operatorLabel(cell: Pick<CellLocation, 'mcc' | 'mnc' | 'operator'>): string {
  return cell.operator?.name ?? `MCC ${cell.mcc} · MNC ${cell.mnc}`;
}

export function operatorKey(mcc: number, mnc: number): string {
  return `${mcc}-${mnc}`;
}

export function formatRange(meters: number | null): string {
  if (meters === null) return 'Not reported';
  return meters >= 1000 ? `about ${(meters / 1000).toFixed(meters >= 10000 ? 0 : 1)} km` : `about ${meters} m`;
}

export function formatSourceDate(iso: string | null): string {
  if (!iso) return 'Not reported';
  return new Date(iso).toLocaleDateString('en-IN', { year: 'numeric', month: 'short', day: 'numeric', timeZone: 'UTC' });
}

export interface CellFilters {
  radios: RadioType[];
  /** `mcc-mnc`, or null for all operators. */
  operator: string | null;
  qualities: CellQuality[];
  /** How records were obtained; empty = all. */
  sources?: CellAcquisition[];
  /** Region code; null = all regions. */
  region?: string | null;
}

export const NO_CELL_FILTERS: CellFilters = { radios: [], operator: null, qualities: [], sources: [], region: null };

/** API query parameters for a filter set (comma lists, as the backend accepts). */
export function filterParams(filters: CellFilters): Record<string, string> {
  const params: Record<string, string> = {};
  if (filters.radios.length) params.radio = filters.radios.join(',');
  if (filters.qualities.length) params.quality = filters.qualities.join(',');
  if (filters.sources?.length) params.acquisition = filters.sources.join(',');
  if (filters.region) params.region = filters.region;
  if (filters.operator) {
    const [mcc, mnc] = filters.operator.split('-');
    params.mcc = mcc;
    params.mnc = mnc;
  }
  return params;
}

export function cellsGeoJSON(cells: CellLocation[]): GeoJSON.FeatureCollection<GeoJSON.Point> {
  return {
    type: 'FeatureCollection',
    features: cells.map((c) => ({
      type: 'Feature',
      id: c.id,
      geometry: { type: 'Point', coordinates: [c.longitude, c.latitude] },
      properties: { id: c.id, radio: c.radio_type, quality: c.quality, samples: c.sample_count ?? 0, coarse: isCoarse(c) },
    })),
  };
}

/** Polygon approximating a circle of `meters` around a point (for the estimated-range ring). */
export function rangeCircle(lng: number, lat: number, meters: number, steps = 64): GeoJSON.Feature<GeoJSON.Polygon> {
  const dLat = meters / 110_574;
  const dLng = meters / (111_320 * Math.cos((lat * Math.PI) / 180));
  const ring: [number, number][] = [];
  for (let i = 0; i <= steps; i++) {
    const a = (i / steps) * 2 * Math.PI;
    ring.push([lng + dLng * Math.cos(a), lat + dLat * Math.sin(a)]);
  }
  return { type: 'Feature', geometry: { type: 'Polygon', coordinates: [ring] }, properties: {} };
}
