export const SITE_NAME = 'RailVerse 3D';
export const SITE_DESCRIPTION =
  "Explore India's railway network on an interactive 3D globe. Search trains and stations, view routes and timetables, and track journeys with clearly labelled data sources.";

export const siteUrl = (process.env.NEXT_PUBLIC_SITE_URL ?? 'http://localhost:3000').replace(/\/$/, '');

/**
 * API base used by browser code. On the website this is the same-origin proxy (src/app/api/data), so the browser
 * never calls Laravel directly. Only the Android app (frontend/mobile) defines RAILVERSE_BROWSER_API_BASE, to call
 * the public API itself. Deliberately not a NEXT_PUBLIC_ variable: Next.js never inlines it into the web bundle.
 */
export const publicApiBase = (process.env.RAILVERSE_BROWSER_API_BASE ?? '/api/data').replace(/\/$/, '');

/** API base used by the Next.js server (may be an internal Docker hostname). Never sent to the browser. */
export const serverApiBase = (process.env.API_INTERNAL_URL ?? 'http://localhost:8080/api/v1').replace(/\/$/, '');

export const RAILWAY_TIMEZONE = 'Asia/Kolkata';

export const SESSION_COOKIE = 'rv_session';
