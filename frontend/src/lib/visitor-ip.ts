import { isIP } from 'node:net';

/**
 * The visitor IP for Laravel rate limiting, taken from the incoming request headers.
 *
 * In production the public nginx overwrites X-Forwarded-For with the TCP peer address, so it holds
 * exactly one value. Only the last entry is used (the one added by our own proxy, never a
 * client-supplied one), and only if it is a valid IP. Server-only: never import from client code.
 */
export function visitorIpFrom(headers: Pick<Headers, 'get'>): string | undefined {
  const candidates = [headers.get('x-forwarded-for')?.split(',').at(-1), headers.get('x-real-ip')];
  for (const raw of candidates) {
    const value = raw?.trim();
    if (value && isIP(value)) return value;
  }
  return undefined;
}
