import { cacheLife } from 'next/cache';
import { headers } from 'next/headers';
import { serverApiBase } from '@/lib/config';
import { visitorIpFrom } from '@/lib/visitor-ip';
import { ApiError } from './errors';
import type {
  BetweenResponse,
  CurrentBetween,
  Disruption,
  DisruptionSummary,
  ProviderPayload,
  Paginated,
  RadarOverview,
  Station,
  StationBoard,
  Train,
  TrainRouteResponse,
} from './types';

/**
 * Server-side API access. Reference data (timetables) is cached with `use cache`;
 * live data is fetched per request and must be rendered inside <Suspense>.
 *
 * Rate limiting: per-request fetches pass `visitorIp` so Laravel limits the visitor, not this
 * server. Cached fetches cannot (their result is shared by all visitors and request headers
 * are unavailable inside `use cache`); Laravel counts them in a shared cache-fill bucket.
 */
export async function apiGet<T>(
  path: string,
  params?: Record<string, string | number | undefined>,
  options: { visitorIp?: string } = {},
): Promise<T> {
  const url = new URL(serverApiBase + path);
  for (const [key, value] of Object.entries(params ?? {})) {
    if (value !== undefined && value !== '') url.searchParams.set(key, String(value));
  }

  let response: Response;
  try {
    const requestHeaders: Record<string, string> = { Accept: 'application/json' };
    if (options.visitorIp) requestHeaders['X-Forwarded-For'] = options.visitorIp;
    response = await fetch(url, { headers: requestHeaders, signal: AbortSignal.timeout(15000) });
  } catch {
    throw new ApiError('The RailVerse API is unreachable.', 0, 'unreachable');
  }

  if (!response.ok) {
    const body = await response.json().catch(() => null);
    throw new ApiError(body?.error?.message ?? `Request failed (${response.status})`, response.status, body?.error?.code, body?.error?.details);
  }

  return (await response.json()) as T;
}

async function orNull<T>(promise: Promise<T>): Promise<T | null> {
  try {
    return await promise;
  } catch (error) {
    if (error instanceof ApiError && error.isNotFound) return null;
    throw error;
  }
}

export async function getTrain(number: string): Promise<Train | null> {
  'use cache';
  cacheLife('minutes');
  const res = await orNull(apiGet<{ data: Train }>(`/trains/${encodeURIComponent(number)}`));
  return res?.data ?? null;
}

export async function getTrainRoute(number: string): Promise<TrainRouteResponse | null> {
  'use cache';
  cacheLife('minutes');
  const res = await orNull(apiGet<{ data: TrainRouteResponse }>(`/trains/${encodeURIComponent(number)}/route`));
  return res?.data ?? null;
}

export async function getStation(code: string): Promise<Station | null> {
  'use cache';
  cacheLife('minutes');
  const res = await orNull(apiGet<{ data: Station }>(`/stations/${encodeURIComponent(code)}`));
  return res?.data ?? null;
}

export async function searchTrains(q: string, page = 1, type?: string): Promise<Paginated<Train>> {
  'use cache';
  cacheLife('minutes');
  return apiGet<Paginated<Train>>('/trains/search', { q, page, type, per_page: 20 });
}

export async function searchStations(q: string, page = 1): Promise<Paginated<Station>> {
  'use cache';
  cacheLife('minutes');
  return apiGet<Paginated<Station>>('/stations/search', { q, page, per_page: 20 });
}

export async function getTrainsBetween(from: string, to: string): Promise<BetweenResponse | null> {
  'use cache';
  cacheLife('minutes');
  return orNull(apiGet<BetweenResponse>('/routes/between', { from, to }));
}

/** Time-dependent: not cached. */
export async function getStationBoard(code: string, hours = 4): Promise<StationBoard | null> {
  return orNull(apiGet<StationBoard>(`/stations/${encodeURIComponent(code)}/live`, { hours }, { visitorIp: await requestVisitorIp() }));
}

/** Time-dependent: not cached. */
export async function getRadarOverview(): Promise<RadarOverview> {
  const res = await apiGet<{ data: RadarOverview }>('/radar/overview', undefined, { visitorIp: await requestVisitorIp() });
  return res.data;
}

/** Verified visitor IP of the current request (uncached server code only). */
async function requestVisitorIp(): Promise<string | undefined> {
  return visitorIpFrom(await headers());
}

/** Provider data, per request (cached by the API). Never throws for provider outages: see meta.status. */
export async function getDisruptions(type = 'all'): Promise<ProviderPayload<{ summary: DisruptionSummary | null; trains: Disruption[] }>> {
  return apiGet('/disruptions', { type }, { visitorIp: await requestVisitorIp() });
}

export async function getCurrentTrainsBetween(from: string, to: string): Promise<ProviderPayload<CurrentBetween>> {
  return apiGet('/routes/between/current', { from, to }, { visitorIp: await requestVisitorIp() });
}
