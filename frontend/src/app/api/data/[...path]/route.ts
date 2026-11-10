import { forbidden, isSameOrigin, upstream } from '@/lib/session';

/**
 * Same-origin proxy for the public Laravel API, so the website's browser code never calls Laravel directly:
 * the browser only talks to this Next.js origin and the request to Laravel is made server-side (API_INTERNAL_URL).
 * Only an explicit allow-list of public endpoints is forwarded (no auth/me/admin), so this cannot reach arbitrary
 * upstream URLs. The visitor IP is forwarded by `upstream()` so Laravel still rate-limits per visitor.
 * The Android app keeps calling the public /api/v1 directly.
 */
const ID = '[0-9A-Za-z]{1,10}';
const ALLOWED_GET = new RegExp(
  '^(' +
    [
      'radar/(overview|trains|network)',
      'trains/(search|types)',
      `trains/${ID}(/(route|live|nearby-trains|cells|schedule|track|punctuality|coaches|disruptions|seats|fare))?`,
      'disruptions(/summary)?',
      'lookup',
      'stations/search',
      `stations/${ID}(/live)?`,
      'cell-locations(/(nearby|statistics|operators|technologies|coverage|regions|\\d{1,12}))?',
      'routes/between(/current)?',
      'routes/[0-9A-Za-z]{4,6}',
      'push/config',
    ].join('|') +
    ')$',
);
const ALLOWED_POST = new RegExp(`^(pnr|pnr/prediction|trains/${ID}/crowd-samples)$`);
const MAX_BODY_BYTES = 64 * 1024;

type Ctx = { params: Promise<{ path: string[] }> };

const notFound = () => Response.json({ error: { code: 'not_found', message: 'Not found.' } }, { status: 404 });

/** Upstream headers worth passing back to the browser. */
const PASSTHROUGH_HEADERS = ['content-type', 'retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining'];

async function relay(response: Response): Promise<Response> {
  if (response.status === 204) return new Response(null, { status: 204 });
  const headers = new Headers({ 'Cache-Control': 'no-store' });
  for (const name of PASSTHROUGH_HEADERS) {
    const value = response.headers.get(name);
    if (value) headers.set(name, value);
  }
  if (!headers.has('content-type')) headers.set('Content-Type', 'application/json');
  return new Response(await response.text(), { status: response.status, headers });
}

export async function GET(request: Request, ctx: Ctx) {
  const joined = (await ctx.params).path.join('/');
  if (!ALLOWED_GET.test(joined)) return notFound();

  const search = new URL(request.url).search;
  return relay(await upstream(`/${joined}${search}`, { request }));
}

export async function POST(request: Request, ctx: Ctx) {
  if (!isSameOrigin(request)) return forbidden();
  const joined = (await ctx.params).path.join('/');
  if (!ALLOWED_POST.test(joined)) return notFound();

  const body = await request.text();
  if (body.length > MAX_BODY_BYTES) {
    return Response.json({ error: { code: 'payload_too_large', message: 'Request body is too large.' } }, { status: 413 });
  }
  return relay(await upstream(`/${joined}`, { method: 'POST', body: body || '{}', request }));
}
