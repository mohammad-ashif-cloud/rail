import { cookies } from 'next/headers';
import { SESSION_COOKIE, serverApiBase } from '@/lib/config';
import { visitorIpFrom } from '@/lib/visitor-ip';

const MAX_AGE = 60 * 60 * 24 * 30; // matches the API token lifetime

export async function getSessionToken(): Promise<string | undefined> {
  return (await cookies()).get(SESSION_COOKIE)?.value;
}

export async function setSessionToken(token: string) {
  (await cookies()).set(SESSION_COOKIE, token, {
    httpOnly: true,
    secure: process.env.NODE_ENV === 'production',
    sameSite: 'lax',
    path: '/',
    maxAge: MAX_AGE,
  });
}

export async function clearSessionToken() {
  (await cookies()).delete(SESSION_COOKIE);
}

/** Calls the Laravel API from the server, attaching the session token when present. */
export async function upstream(
  path: string,
  init: { method?: string; body?: string; token?: string; request?: Request } = {},
): Promise<Response> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (init.body) headers['Content-Type'] = 'application/json';
  if (init.token) headers.Authorization = `Bearer ${init.token}`;
  // Forward the verified visitor IP; the internal nginx listener turns it into Laravel's client address.
  const visitorIp = init.request && visitorIpFrom(init.request.headers);
  if (visitorIp) headers['X-Forwarded-For'] = visitorIp;

  try {
    return await fetch(`${serverApiBase}${path}`, {
      method: init.method ?? 'GET',
      headers,
      body: init.body,
      cache: 'no-store',
      signal: AbortSignal.timeout(15000),
    });
  } catch {
    return Response.json({ error: { code: 'unreachable', message: 'The RailVerse API is unreachable.' } }, { status: 502 });
  }
}

/** Rejects cross-site mutating requests (defence in depth on top of SameSite=Lax). */
export function isSameOrigin(request: Request): boolean {
  const origin = request.headers.get('origin');
  if (!origin) return true;
  try {
    return new URL(origin).host === request.headers.get('host');
  } catch {
    return false;
  }
}

export const forbidden = () => Response.json({ error: { code: 'forbidden', message: 'Cross-site request rejected.' } }, { status: 403 });
