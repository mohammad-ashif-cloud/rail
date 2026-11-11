import { useCallback, useRef, useState } from 'react';
import { api } from '@/lib/api/client';
import { describeError } from '@/lib/api/errors';
import type { Station } from '@/lib/api/types';
import { currentPosition, type LocationError } from '@/lib/native/location';

/** A passenger station near the phone, with the straight-line distance to its dataset coordinates. */
export type NearbyStation = Station & { distance_km: number };

export type NearbyState =
  | { status: 'idle' }
  | { status: 'locating' }
  | { status: 'loading' }
  | { status: 'done'; stations: NearbyStation[] }
  | { status: 'denied' }
  | { status: 'error'; message: string };

/** A fresh answer is reused for this long (the phone rarely moves far while searching). */
const REUSE_MS = 5 * 60_000;
const NEARBY_LIMIT = 5;

/**
 * Rounds a coordinate to 3 decimals (about 100 m): enough to find stations, less precise than the phone's fix.
 * The server uses it for this query only (StationController::nearby).
 */
export const roundCoordinate = (value: number) => Math.round(value * 1000) / 1000;

/**
 * Stations near the phone for the station search fields (one position, no tracking). The position is asked for only
 * after a tap on "Show stations near me", or automatically when location access was already granted.
 */
export function useNearbyStations() {
  const [state, setState] = useState<NearbyState>({ status: 'idle' });
  const busy = useRef(false);
  const fetchedAt = useRef(0);

  const load = useCallback(() => {
    if (busy.current || (fetchedAt.current && Date.now() - fetchedAt.current < REUSE_MS)) return;
    busy.current = true;
    setState({ status: 'locating' });
    currentPosition()
      .then(
        (position) => {
          setState({ status: 'loading' });
          return api
            .get<{ data: NearbyStation[] }>('/stations/nearby', {
              params: { latitude: roundCoordinate(position.lat), longitude: roundCoordinate(position.lng), limit: NEARBY_LIMIT },
            })
            .then((response) => {
              fetchedAt.current = Date.now();
              setState({ status: 'done', stations: response.data.data });
            })
            .catch((err) => setState({ status: 'error', message: describeError(err) }));
        },
        (error: LocationError) =>
          setState(
            error === 'denied'
              ? { status: 'denied' }
              : { status: 'error', message: error === 'unavailable' ? 'Location is not available on this device.' : 'Your position is not available right now.' },
          ),
      )
      .finally(() => {
        busy.current = false;
      });
  }, []);

  /** Loads without asking only when location access was already granted. */
  const loadIfAllowed = useCallback(() => {
    if (fetchedAt.current || busy.current) return;
    navigator.permissions
      ?.query({ name: 'geolocation' })
      .then((permission) => {
        if (permission.state === 'granted') load();
      })
      .catch(() => undefined);
  }, [load]);

  return { state, load, loadIfAllowed };
}
