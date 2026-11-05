'use client';

import { api } from '@/lib/api/client';
import type { Cell } from '@/lib/native/cells';
import type { Fix } from './route';

/** Passengers' opt-in position sharing (anonymous). Server side: docs/crowd-positions.md. */

/** About two points a minute is plenty for a train; the server ignores anything more frequent than 15 s. */
export const SHARE_INTERVAL_MS = 30_000;

export type ShareResult = { accepted: boolean; reason: string | null };

/** Random per-journey token: the server stores only an HMAC of it, so points cannot be linked to a person. */
export function newShareToken(): string {
  // Available in every secure context (HTTPS, localhost, the Android app's https://localhost).
  return crypto.randomUUID();
}

/** `cells`: mobile network cells seen at the same moment (Android app), so the server learns where they are heard. */
export async function sendSample(trainNumber: string, journeyDate: string, token: string, fix: Fix, cells: Cell[] = []): Promise<ShareResult> {
  const r = await api.post<{ data: ShareResult }>(`/trains/${encodeURIComponent(trainNumber)}/crowd-samples`, {
    date: journeyDate,
    token,
    latitude: fix.lat,
    longitude: fix.lng,
    accuracy: fix.accuracy,
    speed: fix.speed,
    recorded_at: fix.timestamp,
    simulated: fix.simulated ?? false,
    ...(cells.length > 0 && { cells: cells.map(({ radio, mcc, mnc, area, cid }) => ({ radio, mcc, mnc, area, cid })) }),
  });
  return r.data.data;
}

/** Why a point was not used, in the passenger's words (reasons from CrowdSampleService). */
export const SHARE_REASONS: Record<string, string> = {
  off_route: "Not used: you don't seem to be on this train's route.",
  ahead_of_timetable: "Not used: this position doesn't match this train's timetable (another train?).",
  journey_not_running: 'Not used: this journey is not running now.',
  simulated_location: 'Not sent: the phone reports a mock (fake) location.',
  inaccurate_fix: 'Waiting for a more accurate GPS fix.',
  stale_fix: 'Waiting for a fresh GPS fix.',
  implausible_speed: 'Not used: the position jumped too far since the last one.',
  route_unknown: 'Not used: this route has no station coordinates.',
};
