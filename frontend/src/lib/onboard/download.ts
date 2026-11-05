'use client';

import { api } from '@/lib/api/client';
import { ApiError } from '@/lib/api/errors';
import type { LiveStatus, ProviderPayload, TrackGeometry, TrainRouteResponse } from '@/lib/api/types';
import { buildPack, type JourneyPack } from './pack';

/**
 * Downloads everything for one journey (the Android app's "Add journey"; the website saves from the train page with
 * data it already has). Track geometry and the live status are optional: the pack still works without them.
 */
export async function downloadPack(trainNumber: string, journeyDate: string): Promise<JourneyPack> {
  const number = trainNumber.trim().toUpperCase();
  let route: TrainRouteResponse;
  try {
    route = (await api.get<{ data: TrainRouteResponse }>(`/trains/${encodeURIComponent(number)}/route`)).data.data;
  } catch (e) {
    if (e instanceof ApiError && e.isNotFound) throw new Error(`Train ${number} was not found.`);
    throw e;
  }
  const [track, live] = await Promise.all([
    api
      .get<ProviderPayload<TrackGeometry>>(`/trains/${encodeURIComponent(number)}/track`)
      .then((r) => (r.data.meta.status === 'ok' ? (r.data.data?.coordinates ?? null) : null))
      .catch(() => null),
    api
      .get<{ data: LiveStatus }>(`/trains/${encodeURIComponent(number)}/live`, { params: { date: journeyDate } })
      .then((r) => r.data.data)
      .catch(() => null),
  ]);
  const pack = buildPack({
    trainNumber: route.train.train_number,
    trainName: route.train.name,
    journeyDate,
    timetableLabel: route.timetable?.label,
    timetableCurrent: route.timetable ? route.timetable.source === 'railradar' : null,
    stops: route.stops,
    track,
    live,
  });
  if (!pack) throw new Error('This route has no station coordinates, so it cannot be tracked offline.');
  return pack;
}
