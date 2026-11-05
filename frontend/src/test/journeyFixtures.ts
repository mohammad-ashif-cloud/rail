import type { JourneyStop, LiveStatus, NearbyTrain, NearbyTrainsResponse, TrainStop } from '@/lib/api/types';

/** Synthetic fixtures only: "Test …" stations, codes starting with T, train numbers starting with 9. */

function stop(sequence: number, code: string, lat: number | null, lng: number | null, arrival: string | null, departure: string | null, isHalt = true, day = 1): TrainStop {
  return {
    sequence,
    station: { code, name: `Test Station ${code}`, latitude: lat, longitude: lng, state: null },
    day,
    arrival_time: arrival,
    departure_time: departure,
    halt_minutes: isHalt && arrival && departure ? 10 : 0,
    is_halt: isHalt,
    distance_km: null,
  };
}

export const TEST_STOPS: TrainStop[] = [
  stop(1, 'TAAA', 20, 75, null, '10:00'),
  stop(2, 'TBBB', 21, 76, '11:00', '11:10'),
  stop(3, 'TPAS', 21.5, 76.5, '11:40', '11:40', false),
  stop(4, 'TCCC', 22, 77, '12:10', null),
];

const CODES = ['TAAA', 'TBBB', 'TPAS', 'TCCC'];
const TIMES: [string | null, string | null][] = [
  [null, '10:00'],
  ['11:00', '11:10'],
  ['11:40', '11:40'],
  ['12:10', null],
];

export function journeyStops(date: string, states: JourneyStop['state'][], confirmed = false): JourneyStop[] {
  return CODES.map((code, i) => ({
    sequence: i + 1,
    station_code: code,
    scheduled_arrival: TIMES[i][0] ? `${date}T${TIMES[i][0]}:00+05:30` : null,
    scheduled_departure: TIMES[i][1] ? `${date}T${TIMES[i][1]}:00+05:30` : null,
    state: states[i],
    confirmed: confirmed && (states[i] === 'passed' || states[i] === 'current'),
    actual_arrival: null,
    actual_departure: null,
    arrival_delay_minutes: null,
    departure_delay_minutes: null,
  }));
}

export function liveStatus(overrides: Partial<LiveStatus> = {}): LiveStatus {
  const date = overrides.journey_date ?? '2026-11-02';
  return {
    train_number: '90001',
    journey_date: date,
    phase: 'current',
    phase_label: 'Current journey',
    running_status: 'running',
    location: { type: 'scheduled', label: 'Timetable projection', latitude: 20.5, longitude: 75.5 },
    delay_minutes: null,
    speed_kmh: null,
    status_text: null,
    last_station: { code: 'TAAA', name: 'Test Station TAAA' },
    last_station_reported: false,
    next_station: null,
    progress_percent: 23.1,
    timeline_basis: 'timetable',
    stops: journeyStops(date, ['current', 'upcoming', 'upcoming', 'upcoming']),
    progress: { percent: 23.1, basis: 'timetable' },
    segment: { from: 'TAAA', to: 'TBBB' },
    provider: null,
    last_reported_at: null,
    freshness: { state: 'not_applicable', age_seconds: null },
    running_days_verified: false,
    notes: [],
    ...overrides,
  };
}

export function futureStatus(date: string): LiveStatus {
  return liveStatus({
    journey_date: date,
    phase: 'future',
    phase_label: 'Scheduled journey',
    running_status: 'unknown',
    location: { type: 'unknown', label: 'Position unknown', latitude: null, longitude: null },
    last_station: null,
    progress_percent: null,
    timeline_basis: 'none',
    stops: journeyStops(date, ['scheduled', 'scheduled', 'scheduled', 'scheduled']),
    progress: { percent: null, basis: null },
    segment: null,
    freshness: { state: 'unknown', age_seconds: null },
  });
}

export function reportedStatus(date: string): LiveStatus {
  const stops = journeyStops(date, ['passed', 'current', 'upcoming', 'upcoming'], true);
  stops[0].actual_departure = `${date}T10:05:00+05:30`;
  stops[0].departure_delay_minutes = 5;
  return liveStatus({
    journey_date: date,
    location: { type: 'estimated', label: 'Estimated from provider report', latitude: 21.2, longitude: 76.2 },
    delay_minutes: 10,
    last_station: { code: 'TBBB', name: 'Test Station TBBB' },
    last_station_reported: true,
    timeline_basis: 'reported',
    stops,
    progress: { percent: 50, basis: 'route_distance' },
    progress_percent: 50,
    segment: { from: 'TBBB', to: 'TPAS' },
    provider: { key: 'railradar', name: 'Test Provider', is_demo: false },
    last_reported_at: `${date}T11:15:00+05:30`,
    freshness: { state: 'fresh', age_seconds: 60 },
  });
}

export function nearbyTrain(number: string, overrides: Partial<NearbyTrain> = {}): NearbyTrain {
  return {
    number,
    name: `Test Train ${number}`,
    from: { code: 'TAAA', name: 'Test Station TAAA' },
    to: { code: 'TCCC', name: 'Test Station TCCC' },
    journey_date: '2026-11-02',
    direction: 'same',
    relative_position: 'ahead',
    approaching: null,
    unknown_reason: null,
    position: {
      latitude: 21.5,
      longitude: 76.5,
      source: 'estimated',
      label: 'Estimated from provider report',
      is_demo: false,
      provider: 'Test Provider',
      updated_at: '2026-11-02T11:20:00+05:30',
      freshness: { state: 'fresh', age_seconds: 120 },
      last_station: { code: 'TBBB', name: 'Test Station TBBB' },
      next_station: { code: 'TCCC', name: 'Test Station TCCC' },
      at_station: false,
      route_km: 60,
      uncertainty_km: 40,
    },
    comparison_basis: 'provider',
    distance_from_selected_km: 25,
    shared_route: { start_station: { code: 'TAAA', name: 'Test Station TAAA' }, end_station: { code: 'TCCC', name: 'Test Station TCCC' }, shared_km: 80, overlap_percent: 100, segments: 1 },
    ...overrides,
  };
}

export function nearbyResponse(date: string, trains: NearbyTrain[], status: NearbyTrainsResponse['meta']['status'] = 'ok'): NearbyTrainsResponse {
  return {
    selected_train: {
      number: '90001',
      name: 'Test Express',
      journey_date: date,
      direction: 'forward',
      from: { code: 'TAAA', name: 'Test Station TAAA' },
      to: { code: 'TCCC', name: 'Test Station TCCC' },
      position: { source: 'scheduled', basis: 'timetable', latitude: 20.5, longitude: 75.5, route_km: 35, is_demo: false },
    },
    nearby_trains: trains,
    meta: {
      status,
      message: status === 'ok' ? null : 'Nearby trains are shown for a journey in progress.',
      position_accuracy: 'mixed',
      counts: {},
      matching_trains: trains.length,
      candidates_considered: trains.length,
      limit: 30,
      notes: ['Along-route distances are approximated from station coordinates; they are not surveyed track distances.'],
      generated_at: `${date}T11:25:00+05:30`,
    },
  };
}

/** One train in each group, with mixed position sources. */
export const NEARBY_MIX: NearbyTrain[] = [
  nearbyTrain('90002'),
  nearbyTrain('90003', {
    relative_position: 'behind',
    comparison_basis: 'mixed',
    distance_from_selected_km: null,
    position: { ...nearbyTrain('x').position!, source: 'scheduled', label: 'Timetable projection', provider: null, updated_at: null, latitude: 20.2, longitude: 75.2 },
  }),
  nearbyTrain('90004', { direction: 'opposite', relative_position: 'opposite', approaching: true, distance_from_selected_km: 30, position: { ...nearbyTrain('x').position!, latitude: 21.8, longitude: 76.8 } }),
  nearbyTrain('90005', { relative_position: 'unknown', unknown_reason: 'no_position', position: null, comparison_basis: null, distance_from_selected_km: null }),
];
