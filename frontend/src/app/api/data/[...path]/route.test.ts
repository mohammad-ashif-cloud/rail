import { beforeEach, describe, expect, it, vi } from 'vitest';

const upstream = vi.fn();
vi.mock('@/lib/session', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/session')>()), upstream }));

const { GET, POST } = await import('./route');

const ctx = (path: string) => ({ params: Promise.resolve({ path: path.split('/') }) });

describe('public API proxy', () => {
  beforeEach(() => {
    upstream.mockReset();
    upstream.mockResolvedValue(Response.json({ data: [] }, { headers: { 'Retry-After': '5', 'Set-Cookie': 'x=1' } }));
  });

  it('forwards allow-listed GET paths with their query string', async () => {
    const request = new Request('http://localhost/api/data/trains/search?q=Test&limit=5');
    const response = await GET(request, ctx('trains/search'));

    expect(response.status).toBe(200);
    expect(upstream).toHaveBeenCalledWith('/trains/search?q=Test&limit=5', { request });
    expect(response.headers.get('retry-after')).toBe('5');
    expect(response.headers.get('set-cookie')).toBeNull();
    expect(await response.json()).toEqual({ data: [] });
  });

  it.each(['trains/90001/live', 'stations/TST/live', 'cell-locations/123', 'radar/trains', 'routes/90001', 'push/config'])(
    'allows GET %s',
    async (path) => {
      expect((await GET(new Request(`http://localhost/api/data/${path}`), ctx(path))).status).toBe(200);
    },
  );

  it.each(['auth/me', 'me/saved-trains', 'admin/cell-imports', 'health', 'trains/90001/secret', 'trains/../admin'])(
    'rejects GET %s without calling the API',
    async (path) => {
      expect((await GET(new Request(`http://localhost/api/data/${path}`), ctx(path))).status).toBe(404);
      expect(upstream).not.toHaveBeenCalled();
    },
  );

  it('forwards allow-listed POSTs and rejects others', async () => {
    const ok = new Request('http://localhost/api/data/pnr', { method: 'POST', body: '{"pnr":"9000000000"}' });
    expect((await POST(ok, ctx('pnr'))).status).toBe(200);
    expect(upstream).toHaveBeenCalledWith('/pnr', { method: 'POST', body: '{"pnr":"9000000000"}', request: ok });

    const login = new Request('http://localhost/api/data/auth/login', { method: 'POST', body: '{}' });
    expect((await POST(login, ctx('auth/login'))).status).toBe(404);
  });

  it('rejects cross-site POSTs', async () => {
    const request = new Request('http://localhost/api/data/pnr', {
      method: 'POST',
      body: '{}',
      headers: { origin: 'https://evil.example', host: 'localhost' },
    });
    expect((await POST(request, ctx('pnr'))).status).toBe(403);
    expect(upstream).not.toHaveBeenCalled();
  });
});
