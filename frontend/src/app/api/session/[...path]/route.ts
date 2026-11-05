import { forbidden, getSessionToken, isSameOrigin, upstream } from '@/lib/session';

/**
 * Authenticated proxy to the Laravel user endpoints. Only an explicit allow-list of paths is
 * forwarded, so this cannot be used to reach arbitrary upstream URLs.
 */
const ALLOWED = /^(auth\/me|me\/(saved-trains(\/[0-9A-Za-z]{4,6})?|alerts(\/\d{1,10})?|notifications|push-subscriptions(\/(remove|test))?))$/;

type Ctx = { params: Promise<{ path: string[] }> };

async function proxy(request: Request, ctx: Ctx, method: 'GET' | 'POST' | 'DELETE') {
  if (method !== 'GET' && !isSameOrigin(request)) return forbidden();

  const { path } = await ctx.params;
  const joined = path.join('/');
  if (!ALLOWED.test(joined)) {
    return Response.json({ error: { code: 'not_found', message: 'Not found.' } }, { status: 404 });
  }

  const token = await getSessionToken();
  if (!token) return Response.json({ error: { code: 'unauthenticated', message: 'Authentication is required.' } }, { status: 401 });

  const body = method === 'POST' ? JSON.stringify(await request.json().catch(() => ({}))) : undefined;
  const response = await upstream(`/${joined}`, { method, body, token, request });
  if (response.status === 204) return new Response(null, { status: 204 });

  return new Response(await response.text(), {
    status: response.status,
    headers: { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' },
  });
}

export const GET = (request: Request, ctx: Ctx) => proxy(request, ctx, 'GET');
export const POST = (request: Request, ctx: Ctx) => proxy(request, ctx, 'POST');
export const DELETE = (request: Request, ctx: Ctx) => proxy(request, ctx, 'DELETE');
