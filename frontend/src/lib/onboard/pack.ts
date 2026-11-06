import type { LiveStatus, TrainStop } from '@/lib/api/types';
import type { DestinationAlarm } from './alarm';
import { placeCells, type PackCell, type PlacedCell } from './cells';
import { buildLine, placeStops, type LngLat, type PlacedStop, type RouteLine } from './route';

/**
 * Everything the on-board page needs for one journey, saved on the device before the trip.
 * `status` is the last provider answer at download time; it is shown with its timestamp, never as current.
 */
export interface JourneyPack {
  id: string;
  version: 1;
  trainNumber: string;
  trainName: string;
  journeyDate: string;
  savedAt: string;
  timetableLabel: string | null;
  /** True for the provider's current timetable, false for the older open dataset (about 2016); absent on older packs. */
  timetableCurrent?: boolean | null;
  stops: TrainStop[];
  line: {
    coordinates: LngLat[];
    /** track = provider railway geometry; stations = straight lines between station coordinates. */
    source: 'track' | 'stations';
  };
  status: { live: LiveStatus; fetchedAt: string } | null;
  /** Optional destination alarm (added after version 1 shipped; absent on older packs). */
  alarm?: DestinationAlarm | null;
  /**
   * Opt-in sharing of this phone's position for this journey (off unless the passenger turns it on). The token is
   * random and only identifies this journey's points on the server (docs/crowd-positions.md).
   */
  share?: { enabled: boolean; token: string } | null;
  /** Mobile network cells learned along the route, for an approximate position without GPS (Android app only). */
  cells?: PackCell[] | null;
  /** Station code -> average arrival delay in minutes over recent runs, for "usually arrives" times (absent on older packs). */
  usual?: Record<string, number> | null;
}

export const packId = (trainNumber: string, journeyDate: string) => `${trainNumber}:${journeyDate}`;

export function buildPack(input: {
  trainNumber: string;
  trainName: string;
  journeyDate: string;
  timetableLabel?: string | null;
  timetableCurrent?: boolean | null;
  stops: TrainStop[];
  track: LngLat[] | null;
  live: LiveStatus | null;
  cells?: PackCell[] | null;
  usual?: Map<string, number> | null;
  now?: Date;
}): JourneyPack | null {
  const stationPoints = input.stops
    .filter((s) => s.station?.latitude != null && s.station?.longitude != null)
    .map((s) => [s.station!.longitude!, s.station!.latitude!] as LngLat);
  const useTrack = !!input.track && input.track.length >= 2;
  const coordinates = useTrack ? input.track! : stationPoints;
  if (coordinates.length < 2) return null;
  const savedAt = (input.now ?? new Date()).toISOString();
  return {
    id: packId(input.trainNumber, input.journeyDate),
    version: 1,
    trainNumber: input.trainNumber,
    trainName: input.trainName,
    journeyDate: input.journeyDate,
    savedAt,
    timetableLabel: input.timetableLabel ?? null,
    timetableCurrent: input.timetableCurrent ?? null,
    stops: input.stops,
    line: { coordinates, source: useTrack ? 'track' : 'stations' },
    // Only a status for this exact journey date is kept.
    status: input.live && input.live.journey_date === input.journeyDate ? { live: input.live, fetchedAt: savedAt } : null,
    cells: input.cells ?? null,
    usual: input.usual && input.usual.size > 0 ? Object.fromEntries(input.usual) : null,
  };
}

export interface PackModel {
  line: RouteLine;
  stops: PlacedStop[];
  /** How far a fix may sit from the line and still count as on this route. */
  offRouteThresholdKm: number;
  /** Saved mobile network cells placed on the line, by cellKey(); empty without any. */
  cells: Map<string, PlacedCell>;
}

export function packModel(pack: Pick<JourneyPack, 'line' | 'stops' | 'journeyDate' | 'cells'>): PackModel {
  const line = buildLine(pack.line.coordinates);
  // Straight lines between stations can sit kilometres away from the real track on curves.
  const offRouteThresholdKm = pack.line.source === 'track' ? 1.5 : 12;
  return {
    line,
    stops: placeStops(line, pack.stops, pack.journeyDate),
    offRouteThresholdKm,
    cells: placeCells(line, pack.cells, offRouteThresholdKm),
  };
}
