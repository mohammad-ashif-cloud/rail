export type LocationType = 'reported' | 'estimated' | 'scheduled' | 'unknown';
export type FreshnessState = 'fresh' | 'stale' | 'expired' | 'not_applicable' | 'unknown';
export type RunningStatus = 'not_started' | 'running' | 'at_station' | 'completed' | 'cancelled' | 'unknown';

export interface StationRef {
  code: string;
  name: string;
}

export interface Station extends StationRef {
  latitude: number | null;
  longitude: number | null;
  city: string | null;
  state: string | null;
  railway_zone: string | null;
  address: string | null;
  has_coordinates: boolean;
  data_source: string;
  trains_calling?: number;
}

export interface TrainStop {
  sequence: number;
  station: (StationRef & { latitude: number | null; longitude: number | null; state: string | null }) | null;
  day: number;
  arrival_time: string | null;
  departure_time: string | null;
  halt_minutes: number | null;
  /** False for pass-through timing points (no passenger halt). */
  is_halt: boolean;
  distance_km: number | null;
}

export interface Train {
  train_number: string;
  name: string;
  train_type: string | null;
  railway_zone: string | null;
  source: StationRef | null;
  destination: StationRef | null;
  distance_km: number | null;
  duration_minutes: number | null;
  departure_time: string | null;
  arrival_time: string | null;
  classes: string[];
  return_train_number: string | null;
  data_source: string;
  stops?: TrainStop[];
}

export interface RouteGeometry {
  type: 'Feature';
  geometry: { type: 'LineString'; coordinates: [number, number][] };
  properties: {
    train_number: string;
    stops: { sequence: number; code: string | null; straight_line_km_from_origin: number | null }[];
    stations_without_coordinates: number;
    note: string;
  };
}

/** railradar = RailRadar's current timetable; dataset = the open dataset (about 2016). */
export type TimetableSource = 'railradar' | 'dataset';

export interface TrainRouteResponse {
  train: Train;
  stops: TrainStop[];
  geometry: RouteGeometry;
  /** Which timetable the stops and times come from (one source for the whole route). */
  timetable?: { source: TimetableSource; label: string; fetched_at: string | null };
}

export interface Freshness {
  state: FreshnessState;
  age_seconds: number | null;
}

export interface ProviderRef {
  key: string;
  name: string;
  is_demo: boolean;
}

/** Where the journey date sits relative to now (backend JourneyPhase). */
export type JourneyPhase = 'past' | 'current' | 'future';

/**
 * Evidence behind the station states, strongest first. Only `reported` confirms a station passage;
 * `estimated` (timetable shifted by a reported delay) and `timetable` never do; `none` = no running data.
 */
export type TimelineBasis = 'reported' | 'estimated' | 'timetable' | 'none';

export type StopState = 'passed' | 'current' | 'upcoming' | 'scheduled';

/** One route point of the selected journey date. Times are ISO-8601 in IST with the actual calendar date. */
export interface JourneyStop {
  sequence: number;
  station_code: string | null;
  scheduled_arrival: string | null;
  scheduled_departure: string | null;
  state: StopState;
  /** True only when the provider observed it (state passed/current with basis reported). */
  confirmed: boolean;
  /** Provider-reported actual times; never forecasts. */
  actual_arrival: string | null;
  actual_departure: string | null;
  arrival_delay_minutes: number | null;
  departure_delay_minutes: number | null;
}

export interface LiveStatus {
  train_number: string;
  journey_date: string;
  phase: JourneyPhase;
  phase_label: string;
  /** Timetable behind the scheduled times and projections. */
  timetable_source?: TimetableSource;
  running_status: RunningStatus;
  location: {
    type: LocationType;
    label: string;
    latitude: number | null;
    longitude: number | null;
    /** Set when the position comes from passengers' shared phone GPS (opt-in), not from a provider. */
    basis?: 'passengers';
    /** Number of passengers' phones behind the position (basis passengers). */
    contributors?: number;
    reported_at?: string;
  };
  delay_minutes: number | null;
  speed_kmh: number | null;
  status_text: string | null;
  last_station: StationRef | null;
  /** The provider itself reported last_station (not filled in from the timetable). */
  last_station_reported: boolean;
  next_station:
    | (StationRef & {
        scheduled_arrival: string | null;
        expected_arrival: string | null;
        /** provider = the provider's current timetable; open_dataset = historical (about 2016) timetable */
        schedule_source: 'provider' | 'open_dataset' | null;
      })
    | null;
  progress_percent: number | null;
  timeline_basis: TimelineBasis;
  stops: JourneyStop[];
  /** route_distance = dataset distance to the reported station; estimated/timetable = elapsed scheduled time. */
  progress: { percent: number | null; basis: 'route_distance' | 'estimated' | 'timetable' | null };
  /** Set when the train is between two route points (not at a station). */
  segment: { from: string | null; to: string | null } | null;
  provider: ProviderRef | null;
  last_reported_at: string | null;
  freshness: Freshness;
  running_days_verified: boolean;
  /** From RailRadar's current timetable; null when running days are unknown. */
  runs_on_date?: boolean | null;
  running_days?: RunDay[] | null;
  running_days_source?: string | null;
  notes: string[];
}

/** Service category from the backend classifier (see backend TrainClassifier). Independent of LocationType. */
export type TrainCategory =
  | 'vande_bharat'
  | 'rajdhani'
  | 'shatabdi'
  | 'duronto'
  | 'garib_rath'
  | 'sampark_kranti'
  | 'superfast'
  | 'express'
  | 'passenger'
  | 'other'
  | 'unknown';

/** What decided the category: the dataset type code, an official brand in the name, or nothing (unknown). */
export type TrainCategoryBasis = 'dataset_type' | 'train_name' | 'none';

export interface RadarTrain {
  train_number: string;
  name: string;
  train_type: string | null;
  /** Optional so an older API (or a missing field) degrades to "unknown". */
  category?: TrainCategory | null;
  category_basis?: TrainCategoryBasis | null;
  journey_date: string;
  running_status: RunningStatus;
  latitude: number;
  longitude: number;
  location_type: LocationType;
  delay_minutes: number | null;
  speed_kmh: number | null;
  next_station_code: string | null;
  next_station_name?: string | null;
  /** From the provider's current timetable only; null when it did not report one. */
  next_scheduled_arrival?: string | null;
  /** Scheduled + provider-reported delay; null otherwise (and always for demo data). */
  next_expected_arrival?: string | null;
  provider_key: string | null;
  provider_name?: string | null;
  /** passengers = shared phone GPS (opt-in) newer than any provider report; absent on older APIs. */
  position_basis?: 'provider' | 'passengers';
  passenger_count?: number | null;
  position_reported_at?: string | null;
  is_demo: boolean;
  last_reported_at: string | null;
  freshness: Freshness;
}

export interface RadarTrainsResponse {
  data: RadarTrain[];
  meta: {
    count: number;
    has_demo_data: boolean;
    live_provider_available: boolean;
    window_minutes: number;
    generated_at: string;
  };
}

export interface ProviderSummary {
  key: string;
  name: string;
  is_active: boolean;
  is_configured: boolean;
  is_demo: boolean;
  circuit_open: boolean;
  last_success_at: string | null;
}

export interface RadarOverview {
  network: { stations: number; stations_with_coordinates: number; trains: number; scheduled_stops: number };
  tracked_journeys: Record<LocationType, number>;
  live_provider_available: boolean;
  providers: ProviderSummary[];
  dataset: { name: string; license: string; url: string; collected: string; imported: boolean };
  generated_at: string;
}

export interface RadarNetwork {
  /** [code, name, latitude, longitude] */
  stations: [string, string, number, number][];
  station_traffic: number[];
  /** [stationIndexA, stationIndexB, scheduledServices] */
  edges: [number, number, number][];
  notes: string[];
  source: string;
}

export interface BoardRow {
  train_number: string;
  train_name: string;
  train_type: string | null;
  from: StationRef | null;
  to: StationRef | null;
  scheduled_arrival: string | null;
  scheduled_departure: string | null;
  halt_minutes: number | null;
  day_offset: number;
  is_origin: boolean;
  is_destination: boolean;
}

export interface StationBoard {
  data: {
    station: StationRef;
    window: { from: string; to: string };
    timezone: string;
    /** RailRadar live board; null when the provider is unavailable. */
    live: LiveBoard | null;
    scheduled: BoardRow[];
  };
  meta: { live_available: boolean; live: ProviderMeta | null; notice: string; source: string };
}

export interface BetweenRow {
  train_number: string;
  name: string;
  train_type: string | null;
  departs: string | null;
  arrives: string | null;
  day_difference: number;
  duration_minutes: number | null;
  stops_between: number;
}

export interface BetweenResponse {
  data: BetweenRow[];
  meta: { from: StationRef; to: StationRef; count: number; notice: string };
}

export interface Paginated<T> {
  data: T[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
}

export interface ApiErrorBody {
  error: { code: string; message: string; details?: Record<string, string[]> };
}

export interface SessionUser {
  id: number;
  name: string;
  email: string;
}

export interface SavedTrain {
  id: number;
  label: string | null;
  train: Train;
  created_at: string;
}

export interface Alert {
  id: number;
  train: { train_number: string; name: string };
  station: StationRef | null;
  alert_type: 'delay_exceeds' | 'approaching_station' | 'cancelled';
  threshold_minutes: number | null;
  is_active: boolean;
  last_triggered_at: string | null;
  created_at: string;
}

export interface AppNotification {
  id: string;
  data: { message: string; train_number: string; location_type: LocationType; observed_at: string | null };
  read_at: string | null;
  created_at: string;
}

// ---- RailRadar-backed features (backend: TrainInsightsService, StationLiveBoardService, DisruptionService, PnrService) ----

export type RunDay = 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat' | 'sun';
export type ProviderStatus = 'ok' | 'not_found' | 'unavailable' | 'disabled';

export interface ProviderMeta {
  status: ProviderStatus;
  provider: ProviderRef;
  /** When RailVerse received it (UTC ISO 8601). */
  fetched_at: string | null;
  notice: string;
  /** False = mapped from the provider's documentation only. */
  verified_mapping: boolean;
  message: string | null;
}

export interface ProviderPayload<T> {
  data: T | null;
  meta: ProviderMeta;
}

export interface ProviderStationRef {
  code: string;
  name: string | null;
}

export interface TrainSchedule {
  train: {
    number: string;
    name: string | null;
    type: string | null;
    category: string | null;
    source: ProviderStationRef | null;
    destination: ProviderStationRef | null;
    run_days: RunDay[] | null;
    distance_km: number | null;
    duration_minutes: number | null;
    average_speed_kmh: number | null;
    max_speed_kmh: number | null;
    total_halts: number | null;
    return_train: string | null;
    classes: string[];
    coach_position: string | null;
  };
  route: {
    sequence: number | null;
    station: ProviderStationRef | null;
    arrival: string | null;
    departure: string | null;
    arrival_day: number | null;
    departure_day: number | null;
    distance_km: number | null;
    is_halt: boolean | null;
    platform: string | null;
  }[];
}

export interface TrackGeometry {
  /** [lng, lat] along the railway track. */
  coordinates: [number, number][];
}

export interface Punctuality {
  summary: {
    average_arrival_delay_minutes: number | null;
    average_departure_delay_minutes: number | null;
    punctuality_percent: number | null;
    max_delay_station: { code: string; name: string | null; delay_minutes: number | null } | null;
  };
  stations: {
    sequence: number | null;
    code: string | null;
    name: string | null;
    day: number | null;
    scheduled_arrival: string | null;
    scheduled_departure: string | null;
    average_arrival_delay_minutes: number | null;
    average_departure_delay_minutes: number | null;
  }[];
  basis: string;
}

export interface CoachFormation {
  station: { code: string; name: string | null; platform: string | null } | null;
  reversal: boolean | null;
  total_coaches: number | null;
  formation: string | null;
  coaches: {
    position: number | null;
    code: string | null;
    class_type: string | null;
    class_name: string | null;
    category: string | null;
    is_extra: boolean;
  }[];
}

export interface SeatAvailability {
  train_number: string | null;
  train_name: string | null;
  class_code: string | null;
  quota_code: string | null;
  generated_at: string | null;
  calendar: {
    date: string;
    status: string | null;
    /** Seen: AVAILABLE, RAC, WAITLIST, REGRET. */
    status_code: string | null;
    is_available: boolean | null;
    available_seats: number | null;
    waitlist_number: number | null;
    waitlist_type: string | null;
  }[];
}

export interface FareQuote {
  train_number: string | null;
  train_name: string | null;
  distance_km: number | null;
  currency: 'INR';
  total_fare: number;
  breakdown: Record<string, number>;
  generated_at: string | null;
}

export interface Disruption {
  number: string;
  name: string | null;
  type: string | null;
  journey_date: string | null;
  source: ProviderStationRef | null;
  destination: ProviderStationRef | null;
  /** Seen: CANCELLED, PARTIALLY_CANCELLED, DIVERTED, RESCHEDULED, MULTIPLE. */
  primary_type: string | null;
  running_status: string | null;
  message: string | null;
  exceptions: { type: string; message: string | null }[];
  rescheduled: {
    station: ProviderStationRef | null;
    new_departure_time: string | null;
    new_departure_date: string | null;
    delay_minutes: number | null;
  } | null;
  partially_cancelled: {
    change: string | null;
    cancelled_from: string | null;
    cancelled_to: string | null;
    new_station: string | null;
    short_originated: boolean | null;
    short_terminated: boolean | null;
  } | null;
  diverted: {
    from: ProviderStationRef | null;
    to: ProviderStationRef | null;
    distance_km: number | null;
    skipped_station_codes: string[];
    via: { code: string; name: string | null; is_halt: boolean | null }[];
  } | null;
  updated_at: string | null;
  /** RailVerse has a page for this train. */
  in_dataset?: boolean;
}

export interface DisruptionSummary {
  total: number | null;
  cancelled: number | null;
  partially_cancelled: number | null;
  partial_source: number | null;
  partial_destination: number | null;
  diverted: number | null;
  rescheduled: number | null;
  updated_at: string | null;
}

export interface LiveBoard {
  window: { from: string | null; to: string | null; hours_back: number | null; hours_ahead: number | null };
  trains: {
    number: string;
    name: string | null;
    type: string | null;
    from: string | null;
    to: string | null;
    scheduled_arrival: string | null;
    scheduled_departure: string | null;
    day: number | null;
    is_halt: boolean | null;
    platform: string | null;
    live: {
      /** Seen: at-station, departed, upcoming, not-started. */
      state: string | null;
      journey_date: string | null;
      expected_arrival: string | null;
      expected_departure: string | null;
      delay_minutes: number | null;
    } | null;
  }[];
}

export interface CurrentBetween {
  from: ProviderStationRef | null;
  to: ProviderStationRef | null;
  trains: {
    number: string;
    name: string | null;
    type: string | null;
    run_days: RunDay[] | null;
    departs: string | null;
    departure_day: number | null;
    arrives: string | null;
    arrival_day: number | null;
    distance_km: number | null;
    duration_minutes: number | null;
    halts_between: number | null;
    live: {
      type: string | null;
      start_date: string | null;
      expected_arrival: string | null;
      platform: string | null;
      delay_minutes: number | null;
    } | null;
  }[];
}

export interface ProviderTrainHit {
  number: string;
  name: string | null;
  source: ProviderStationRef | null;
  destination: ProviderStationRef | null;
  run_days: RunDay[] | null;
  in_dataset: boolean;
}

export interface ProviderStationHit {
  code: string;
  name: string | null;
  city: string | null;
  in_dataset: boolean;
}

export interface PnrStatus {
  train: {
    number: string | null;
    name: string | null;
    source: ProviderStationRef | null;
    destination: ProviderStationRef | null;
    boarding: ProviderStationRef | null;
    reserved_to: ProviderStationRef | null;
  };
  journey: { date: string | null; class: string | null; quota: string | null; fare: string | null };
  chart: { prepared: boolean | null; status: string | null };
  passengers: {
    number: number | null;
    booking_status: string | null;
    current_status: string | null;
    coach: string | null;
    berth: number | null;
    berth_type: string | null;
    confirmed: boolean | null;
    rac: boolean | null;
    waitlisted: boolean | null;
    cancelled: boolean | null;
  }[];
}

export interface PnrPrediction {
  probability: number;
  summary: string | null;
  trends: { journey_date: string | null; final_status: string | null; train_number: string | null }[];
}

// ---- Nearby trains on a route (backend: NearbyTrainsService) ----

export type RelativePosition = 'ahead' | 'behind' | 'level' | 'opposite' | 'unknown';

export interface NearbyTrain {
  number: string;
  name: string;
  from: StationRef | null;
  to: StationRef | null;
  /** Start date of the journey this position belongs to (IST). */
  journey_date: string | null;
  /** Relative to the selected train's direction of travel. */
  direction: 'same' | 'opposite';
  relative_position: RelativePosition;
  /** Opposite direction only: still ahead of the selected train (coming towards it). */
  approaching: boolean | null;
  unknown_reason: 'no_position' | 'off_shared_route' | 'selected_position_unknown' | null;
  position: {
    latitude: number;
    longitude: number;
    /** reported / estimated come from the provider; scheduled is a timetable projection. */
    source: LocationType;
    label: string;
    is_demo: boolean;
    provider: string | null;
    updated_at: string | null;
    freshness: Freshness;
    last_station: StationRef | null;
    next_station: StationRef | null;
    at_station: boolean;
    /** Along the selected route, approximated from station coordinates. */
    route_km: number | null;
    /** The train could be anywhere on this length of the route (segment between stations). */
    uncertainty_km: number | null;
  } | null;
  /** provider = both positions from the provider; mixed/timetable = no verified comparison. */
  comparison_basis: 'provider' | 'mixed' | 'timetable' | null;
  /** Only when both positions come from the provider. */
  distance_from_selected_km: number | null;
  shared_route: {
    start_station: StationRef | null;
    end_station: StationRef | null;
    shared_km: number;
    overlap_percent: number;
    segments: number;
  };
}

export interface NearbyTrainsResponse {
  selected_train: {
    number: string;
    name: string;
    journey_date: string;
    direction: 'forward';
    from: StationRef | null;
    to: StationRef | null;
    position: {
      source: LocationType;
      basis: TimelineBasis;
      latitude: number | null;
      longitude: number | null;
      route_km: number | null;
      is_demo: boolean;
    } | null;
  };
  nearby_trains: NearbyTrain[];
  meta: {
    status: 'ok' | 'not_current' | 'selected_position_unknown';
    message: string | null;
    position_accuracy: 'none' | 'mixed' | LocationType;
    counts: Partial<Record<RelativePosition, number>>;
    matching_trains: number;
    candidates_considered: number;
    limit: number;
    notes: string[];
    generated_at: string;
  };
}

/* Static cell locations (docs/opencellid-api.md). Estimated cell positions, never live connections. */
export type RadioType = 'GSM' | 'UMTS' | 'LTE' | 'NR' | 'NBIOT' | 'CDMA';
export type CellQuality = 'high' | 'medium' | 'low' | 'unknown';
/** export = bulk CSV export; area_api / cell_api = API answers with rounded coordinates. */
export type CellAcquisition = 'export' | 'area_api' | 'cell_api';
export type CoordinatePrecision = 'export_as_delivered' | 'coarse_api_estimate' | 'api_rounded';

export interface CellAttribution {
  text: string;
  source_url: string;
  licence: string;
  licence_url: string;
  modifications: string;
}

export interface CellLocation {
  id: number;
  radio_type: RadioType;
  mcc: number;
  mnc: number;
  /** Only when a verified MCC/MNC mapping is configured. */
  operator: { name: string; reference: string } | null;
  area_code: number;
  area_code_type: 'LAC' | 'TAC' | 'NID';
  cell_id: number;
  unit: number | null;
  unit_type: 'PSC' | 'PCI' | null;
  latitude: number;
  longitude: number;
  location_basis: 'estimated';
  acquisition_method: CellAcquisition;
  coordinate_precision: CoordinatePrecision;
  coordinate_decimals: number | null;
  /** Half the rounding step in metres (how far the true estimate can be from the shown point); not a radio range. */
  coordinate_uncertainty_m: number | null;
  precision_note: string | null;
  estimated_range_m: number | null;
  sample_count: number | null;
  quality: CellQuality;
  source: string;
  region_code: string;
  source_created_at: string | null;
  source_updated_at: string | null;
  /** When RailVerse received an API record. */
  source_retrieved_at: string | null;
  distance_km?: number;
}

export interface CellMeta {
  source: string;
  region?: string;
  count?: number;
  truncated?: boolean;
  radius_km?: number;
  generated_at: string;
  notice: string;
  attribution: CellAttribution;
}

export interface CellLocationsResponse {
  data: CellLocation[];
  meta: CellMeta;
}

export interface CellOperator {
  mcc: number;
  mnc: number;
  operator: { name: string; reference: string } | null;
  count: number;
}

export interface CellRegion {
  code: string;
  name: string;
  places: string[];
  boundary_note: string;
}

export interface CellImportSummary {
  id: number;
  mode: 'full' | 'diff' | 'api';
  status: string;
  snapshot_date: string | null;
  completed_at: string | null;
  inserted_rows: number;
  updated_rows: number;
  rejected_rows: number;
  valid_row_percent: number | null;
}

export interface CellStatistics {
  region: { code: string; name: string; places: string[]; boundary_note: string };
  total_cells: number;
  by_radio: { radio_type: RadioType; count: number }[];
  by_quality: Partial<Record<CellQuality, number>>;
  by_acquisition: Partial<Record<CellAcquisition, number>>;
  newest_retrieval: string | null;
  freshness: {
    oldest_source_update: string | null;
    newest_source_update: string | null;
    updated_within: Record<string, number>;
    note: string;
  };
  last_import: CellImportSummary | null;
  last_full_import: CellImportSummary | null;
}
