export const SITE_NAME = 'RailVerse 3D';
export const SITE_DESCRIPTION =
  "Explore India's railway network on an interactive 3D globe. Search trains and stations, view routes and timetables, and track journeys with clearly labelled data sources.";

export const siteUrl = (process.env.NEXT_PUBLIC_SITE_URL ?? 'http://localhost:3000').replace(/\/$/, '');

/** API base used by the browser. */
export const publicApiBase = (process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://localhost:8080/api/v1').replace(/\/$/, '');

/** API base used by the Next.js server (may be an internal Docker hostname). */
export const serverApiBase = (process.env.API_INTERNAL_URL ?? publicApiBase).replace(/\/$/, '');

export const RAILWAY_TIMEZONE = 'Asia/Kolkata';

export const SESSION_COOKIE = 'rv_session';
