/**
 * Recent searches on the app's Home screen: the last trains opened and the last stations picked. Kept in this
 * phone's storage only; nothing is sent anywhere.
 */
export interface RecentTrain {
  number: string;
  name: string;
  /** Origin and destination station codes. */
  from: string | null;
  to: string | null;
}

export interface RecentStation {
  code: string;
  name: string;
  state: string | null;
}

export const RECENT_LIMIT = 5;
const TRAINS_KEY = 'rv-app-recent-trains';
const STATIONS_KEY = 'rv-app-recent-stations';

export const readRecentTrains = () => read(TRAINS_KEY, isTrain);
export const readRecentStations = () => read(STATIONS_KEY, isStation);

/** Puts `train` first (once) and returns the new list. */
export const addRecentTrain = (list: RecentTrain[], train: RecentTrain) => add(TRAINS_KEY, list, train, (t) => t.number);
export const addRecentStation = (list: RecentStation[], station: RecentStation) => add(STATIONS_KEY, list, station, (s) => s.code);

export function clearRecentTrains(): RecentTrain[] {
  write(TRAINS_KEY, []);
  return [];
}

function read<T>(key: string, valid: (value: unknown) => value is T): T[] {
  try {
    const parsed: unknown = JSON.parse(localStorage.getItem(key) ?? '[]');
    return Array.isArray(parsed) ? parsed.filter(valid).slice(0, RECENT_LIMIT) : [];
  } catch {
    return [];
  }
}

function add<T>(key: string, list: T[], entry: T, id: (item: T) => string): T[] {
  const next = [entry, ...list.filter((item) => id(item) !== id(entry))].slice(0, RECENT_LIMIT);
  write(key, next);
  return next;
}

function write(key: string, list: unknown[]) {
  try {
    localStorage.setItem(key, JSON.stringify(list));
  } catch {
    // History is a convenience: without storage (private mode, full disk) it lasts until the app closes.
  }
}

const isText = (v: unknown) => typeof v === 'string' && v.length > 0 && v.length <= 120;
const isCodeOrNull = (v: unknown) => v === null || (typeof v === 'string' && /^[A-Za-z0-9]{1,8}$/.test(v));

function isTrain(value: unknown): value is RecentTrain {
  if (!value || typeof value !== 'object') return false;
  const t = value as Record<string, unknown>;
  return typeof t.number === 'string' && /^[0-9A-Za-z]{4,6}$/.test(t.number) && isText(t.name) && isCodeOrNull(t.from) && isCodeOrNull(t.to);
}

function isStation(value: unknown): value is RecentStation {
  if (!value || typeof value !== 'object') return false;
  const s = value as Record<string, unknown>;
  return typeof s.code === 'string' && /^[A-Za-z0-9]{1,8}$/.test(s.code) && isText(s.name) && (s.state === null || typeof s.state === 'string');
}
