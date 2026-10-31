// @vitest-environment node
import { afterEach, describe, expect, it, vi } from 'vitest';
import { visitorIpFrom } from './visitor-ip';

vi.mock('next/headers', () => ({
  headers: vi.fn(async () => new Headers({ 'x-forwarded-for': '203.0.113.10' })),
  cookies: vi.fn(async () => ({ get: () => undefined })),
}));
vi.mock('next/cache', () => ({ cacheLife: () => undefined }));

const h = (init: Record<string, string>) => new Headers(init);

describe('visitorIpFrom', () => {
  it('uses the single address set by the ingress proxy', () => {
    expect(visitorIpFrom(h({ 'x-forwarded-for': '203.0.113.10' }))).toBe('203.0.113.10');
    expect(visitorIpFrom(h({ 'x-forwarded-for': '2001:db8::1' }))).toBe('2001:db8::1');
  });

  it('ignores client-supplied entries before the last one', () => {
    expect(visitorIpFrom(h({ 'x-forwarded-for': '1.2.3.4, 203.0.113.10' }))).toBe('203.0.113.10');
  });

  it('rejects values that are not IP addresses', () => {
    expect(visitorIpFrom(h({ 'x-forwarded-for': 'evil, <script>' }))).toBeUndefined();
    const raw = { get: (name: string) => (name === 'x-forwarded-for' ? '203.0.113.10\r\nX-Injected: 1' : null) };
    expect(visitorIpFrom(raw)).toBeUndefined();
    expect(visitorIpFrom(h({}))).toBeUndefined();
  });

  it('falls back to X-Real-IP', () => {
    expect(visitorIpFrom(h({ 'x-real-ip': '198.51.100.20' }))).toBe('198.51.100.20');
  });
});

describe('forwarding to Laravel', () => {
  afterEach(() => vi.unstubAllGlobals());

  function captureFetch() {
    const calls: { url: string; headers: Record<string, string> }[] = [];
    vi.stubGlobal('fetch', vi.fn(async (url: string | URL, init?: RequestInit) => {
      calls.push({ url: String(url), headers: (init?.headers ?? {}) as Record<string, string> });
      return Response.json({ data: { station: null, entries: [] } });
    }));
    return calls;
  }

  it('session proxy forwards only the verified visitor IP', async () => {
    const calls = captureFetch();
    const { upstream } = await import('./session');
    const request = new Request('https://example.test/api/session/login', {
      headers: { 'x-forwarded-for': '6.6.6.6, 203.0.113.10' },
    });

    await upstream('/auth/me', { request });

    expect(calls[0].headers['X-Forwarded-For']).toBe('203.0.113.10');
  });

  it('session proxy sends no forwarded header without a valid visitor IP', async () => {
    const calls = captureFetch();
    const { upstream } = await import('./session');

    await upstream('/auth/me', { request: new Request('https://example.test/', { headers: { 'x-forwarded-for': 'garbage' } }) });

    expect(calls[0].headers['X-Forwarded-For']).toBeUndefined();
  });

  it('per-request server rendering forwards the visitor IP (regression: shared limit)', async () => {
    const calls = captureFetch();
    const { getStationBoard } = await import('./api/server');

    await getStationBoard('TSTA');

    expect(calls[0].url).toContain('/stations/TSTA/live');
    expect(calls[0].headers['X-Forwarded-For']).toBe('203.0.113.10');
  });

  it('apiGet without a visitor sends no forwarded header (shared cache fill)', async () => {
    const calls = captureFetch();
    const { apiGet } = await import('./api/server');

    await apiGet('/trains/types');

    expect(calls[0].headers['X-Forwarded-For']).toBeUndefined();
  });
});
