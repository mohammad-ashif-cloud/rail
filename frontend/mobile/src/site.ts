import { Radar, Ticket, type LucideIcon } from 'lucide-react';
import { isOnboardPath } from '@/components/layout/AppHandoff';

/**
 * Website sections the app's tab bar opens in the in-app browser. Home and On-board are the app's own (bundled)
 * screens; trains, stations and routes are searched from Home.
 */
export const SITE_TABS: { href: string; label: string; icon: LucideIcon }[] = [
  { href: '/', label: 'Radar', icon: Radar },
  { href: '/pnr', label: 'PNR', icon: Ticket },
];

export const siteLink = (siteUrl: string, href: string) => `${siteUrl.replace(/\/$/, '')}${href}`;

/** A website page that the app's On-board screen should take over. */
export interface OnboardHandoff {
  /** Saved journey to open ("<train number>:<journey date>"), when the link names one. */
  packId: string | null;
  trainNumber: string | null;
  journeyDate: string | null;
  /** The site asked On-board to start GPS tracking right away ("Switch to GPS"). */
  startGps: boolean;
}

const PACK_ID = /^([0-9A-Za-z]{4,6}):(\d{4}-\d{2}-\d{2})$/;

/** Returns the handoff when `url` is the site's On-board page, otherwise null. Other hosts are never taken over. */
export function onboardHandoff(url: string | undefined, siteUrl: string): OnboardHandoff | null {
  if (!url) return null;
  let parsed: URL;
  try {
    parsed = new URL(url);
  } catch {
    return null;
  }
  if (parsed.origin !== new URL(siteUrl).origin || !isOnboardPath(parsed.pathname)) return null;
  let id: string;
  try {
    id = decodeURIComponent(parsed.hash.slice(1));
  } catch {
    id = '';
  }
  const match = PACK_ID.exec(id);
  return {
    packId: match ? id : null,
    trainNumber: match?.[1] ?? null,
    journeyDate: match?.[2] ?? null,
    startGps: parsed.searchParams.get('start') === 'gps',
  };
}
