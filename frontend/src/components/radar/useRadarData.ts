'use client';

import { useCallback, useEffect, useState } from 'react';
import { api } from '@/lib/api/client';
import { describeError } from '@/lib/api/errors';
import type { RadarNetwork, RadarOverview, RadarTrainsResponse, TrainRouteResponse } from '@/lib/api/types';
import type { OutlineData } from './globe/Outlines';

const TRAINS_POLL_MS = 30_000;

type Load<T> = { data: T | null; error: string | null; loading: boolean };

const initial = { data: null, error: null, loading: true };

/** Radar data. Category filtering happens client-side so counts and the map always match the same response. */
export function useRadarData() {
  const [outlines, setOutlines] = useState<{ land: OutlineData | null; india: OutlineData | null }>({ land: null, india: null });
  const [network, setNetwork] = useState<Load<RadarNetwork>>(initial);
  const [overview, setOverview] = useState<Load<RadarOverview>>(initial);
  const [trains, setTrains] = useState<Load<RadarTrainsResponse>>(initial);
  const [refreshedAt, setRefreshedAt] = useState<Date | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    Promise.all(
      ['/geo/land.json', '/geo/india.json'].map((u) => fetch(u, { signal: controller.signal }).then((r) => r.json() as Promise<OutlineData>)),
    )
      .then(([land, india]) => setOutlines({ land, india }))
      .catch(() => undefined);

    api
      .get<{ data: RadarNetwork }>('/radar/network', { signal: controller.signal })
      .then((r) => setNetwork({ data: r.data.data, error: null, loading: false }))
      .catch((e) => !controller.signal.aborted && setNetwork({ data: null, error: describeError(e), loading: false }));

    api
      .get<{ data: RadarOverview }>('/radar/overview', { signal: controller.signal })
      .then((r) => setOverview({ data: r.data.data, error: null, loading: false }))
      .catch((e) => !controller.signal.aborted && setOverview({ data: null, error: describeError(e), loading: false }));

    return () => controller.abort();
  }, []);

  const loadTrains = useCallback(
    async (signal?: AbortSignal) => {
      try {
        const r = await api.get<RadarTrainsResponse>('/radar/trains', { signal });
        setTrains({ data: r.data, error: null, loading: false });
        setRefreshedAt(new Date());
      } catch (e) {
        if (!signal?.aborted) setTrains((prev) => ({ data: prev.data, error: describeError(e), loading: false }));
      }
    },
    [],
  );

  useEffect(() => {
    const controller = new AbortController();
    void loadTrains(controller.signal);
    const id = setInterval(() => {
      if (document.visibilityState === 'visible') void loadTrains(controller.signal);
    }, TRAINS_POLL_MS);
    return () => {
      controller.abort();
      clearInterval(id);
    };
  }, [loadTrains]);

  return { outlines, network, overview, trains, refreshedAt, reloadTrains: () => loadTrains() };
}

export function useTrainRoute(trainNumber: string | null) {
  const [route, setRoute] = useState<TrainRouteResponse | null>(null);

  useEffect(() => {
    if (!trainNumber) return;
    const controller = new AbortController();
    api
      .get<{ data: TrainRouteResponse }>(`/trains/${trainNumber}/route`, { signal: controller.signal })
      .then((r) => setRoute(r.data.data))
      .catch(() => !controller.signal.aborted && setRoute(null));
    return () => controller.abort();
  }, [trainNumber]);

  return trainNumber && route?.train.train_number === trainNumber ? route : null;
}
