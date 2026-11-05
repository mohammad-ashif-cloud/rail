import type { Cell } from '@/lib/native/cells';
import { project, type PlacedStop, type RouteLine } from './route';

/**
 * Approximate position from the mobile network cells the phone sees, for when GPS has no fix (inside a coach, in
 * cuttings). Works offline: the cells learned along the route are saved with the journey (GET /trains/{n}/cells,
 * docs/crowd-positions.md). Always an estimate with a range of kilometres, never shown as GPS.
 */

/** One learned cell as the server sends it: where along the line it is heard (centre) and how far (range). */
export interface PackCell {
  radio: Cell['radio'];
  mcc: number;
  mnc: number;
  area: number;
  cid: number;
  latitude: number;
  longitude: number;
  range_km: number;
  samples: number;
}

export interface PlacedCell {
  alongKm: number;
  rangeKm: number;
  samples: number;
}

export interface NetworkEstimate {
  alongKm: number;
  /** Half-width of the stretch of line the train is somewhere in. */
  rangeKm: number;
  /** Cells the phone saw, and how many of them are known on this route. */
  seen: number;
  matched: number;
  /** Last halt certainly passed and first halt certainly ahead, given the range (null at the ends of the route). */
  passed: PlacedStop | null;
  ahead: PlacedStop | null;
  /** A halt within the range, closest first: the train may be at or near it. */
  near: PlacedStop | null;
  timestamp: number;
}

/** Wider than this, an estimate says nothing useful ("somewhere in the next 50 km"): none is shown. */
export const MAX_ESTIMATE_RANGE_KM = 25;
/** The connected cell is the strongest hint; neighbours are heard further away. */
const CONNECTED_WEIGHT = 3;

export const cellKey = (c: Pick<Cell, 'radio' | 'mcc' | 'mnc' | 'area' | 'cid'>) => `${c.radio}:${c.mcc}:${c.mnc}:${c.area}:${c.cid}`;

/** Places the saved cells on this pack's line; cells too far from it (another line nearby) are dropped. */
export function placeCells(line: RouteLine, cells: PackCell[] | null | undefined, offRouteThresholdKm: number): Map<string, PlacedCell> {
  const placed = new Map<string, PlacedCell>();
  if (!cells || line.points.length < 2) return placed;
  for (const c of cells) {
    const p = project(line, c.latitude, c.longitude);
    if (!p || p.offKm > offRouteThresholdKm + c.range_km) continue;
    placed.set(cellKey(c), { alongKm: p.alongKm, rangeKm: c.range_km, samples: c.samples });
  }
  return placed;
}

export function estimateFromCells(placed: Map<string, PlacedCell>, stops: PlacedStop[], seen: Cell[], timestamp: number): NetworkEstimate | null {
  const matches = seen.flatMap((c) => {
    const p = placed.get(cellKey(c));
    return p ? [{ ...p, weight: (c.registered ? CONNECTED_WEIGHT : 1) * Math.sqrt(Math.min(p.samples, 50)) }] : [];
  });
  if (matches.length === 0) return null;
  const total = matches.reduce((sum, m) => sum + m.weight, 0);
  const alongKm = matches.reduce((sum, m) => sum + m.alongKm * m.weight, 0) / total;
  // Every matched cell must be heard somewhere in the range: cells that disagree widen it rather than being averaged away.
  const rangeKm = Math.max(...matches.map((m) => Math.abs(m.alongKm - alongKm) + m.rangeKm));
  if (rangeKm > MAX_ESTIMATE_RANGE_KM) return null;

  const halts = stops.filter((s) => s.isHalt && s.alongKm !== null);
  let passed: PlacedStop | null = null;
  let ahead: PlacedStop | null = null;
  let near: PlacedStop | null = null;
  for (const s of halts) {
    const d = s.alongKm! - alongKm;
    if (d < -rangeKm) passed = s;
    else if (d > rangeKm) ahead ??= s;
    else if (!near || Math.abs(d) < Math.abs(near.alongKm! - alongKm)) near = s;
  }
  return { alongKm, rangeKm, seen: seen.length, matched: matches.length, passed, ahead, near, timestamp };
}
