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

export interface TrainRouteResponse {
  train: Train;
  stops: TrainStop[];
  geometry: RouteGeometry;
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

export interface LiveStatus {
  train_number: string;
  journey_date: string;
  running_status: RunningStatus;
  location: { type: LocationType; label: string; latitude: number | null; longitude: number | null };
  delay_minutes: number | null;
  speed_kmh: number | null;
  status_text: string | null;
  last_station: StationRef | null;
  next_station:
    | (StationRef & {
        scheduled_arrival: string | null;
        expected_arrival: string | null;
        /** provider = the provider's current timetable; open_dataset = historical (about 2016) timetable */
        schedule_source: 'provider' | 'open_dataset' | null;
      })
    | null;
  progress_percent: number | null;
  provider: ProviderRef | null;
  last_reported_at: string | null;
  freshness: Freshness;
  running_days_verified: boolean;
  notes: string[];
}

export interface RadarTrain {
  train_number: string;
  name: string;
  train_type: string | null;
  journey_date: string;
  running_status: RunningStatus;
  latitude: number;
  longitude: number;
  location_type: LocationType;
  delay_minutes: number | null;
  speed_kmh: number | null;
  next_station_code: string | null;
  provider_key: string | null;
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
    live: null;
    scheduled: BoardRow[];
  };
  meta: { live_available: boolean; notice: string; source: string };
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
  alert_type: 'delay_exceeds' | 'approaching_station';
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
