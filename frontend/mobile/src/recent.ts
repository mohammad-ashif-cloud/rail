/** Recent searches on the app's Home screen. Kept in this phone's storage only; nothing is sent anywhere. */
export interface RecentSearch {
  kind: 'train' | 'station' | 'route';
  /** Website path the search opened, e.g. "/trains/12488". Also the identity of the entry. */
  href: string;
  primary: string;
  secondary?: string;
}

const KEY = 'rv-app-recent';
export const RECENT_LIMIT = 8;

export function readRecent(): RecentSearch[] {
  try {
    const parsed: unknown = JSON.parse(localStorage.getItem(KEY) ?? '[]');
    return Array.isArray(parsed) ? parsed.filter(isRecent).slice(0, RECENT_LIMIT) : [];
  } catch {
    return [];
  }
}

/** Puts `entry` first (once) and returns the new list; storage failures (private mode) only lose the history. */
export function addRecent(list: RecentSearch[], entry: RecentSearch): RecentSearch[] {
  const next = [entry, ...list.filter((r) => r.href !== entry.href)].slice(0, RECENT_LIMIT);
  write(next);
  return next;
}

export function clearRecent(): RecentSearch[] {
  write([]);
  return [];
}

function write(list: RecentSearch[]) {
  try {
    localStorage.setItem(KEY, JSON.stringify(list));
  } catch {
    // History is a convenience: without storage it lasts until the app closes.
  }
}

function isRecent(value: unknown): value is RecentSearch {
  if (!value || typeof value !== 'object') return false;
  const r = value as Record<string, unknown>;
  return (r.kind === 'train' || r.kind === 'station' || r.kind === 'route') && typeof r.href === 'string' && r.href.startsWith('/') && typeof r.primary === 'string';
}
