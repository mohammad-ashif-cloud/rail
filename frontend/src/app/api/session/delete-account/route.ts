import { clearSessionToken, forbidden, getSessionToken, isSameOrigin, upstream } from '@/lib/session';

/** Deletes the signed-in account (password re-checked by the API), then forgets the session cookie. */
export async function POST(request: Request) {
  if (!isSameOrigin(request)) return forbidden();
  const token = await getSessionToken();
  if (!token) return Response.json({ error: { code: 'unauthenticated', message: 'Authentication is required.' } }, { status: 401 });

  const { password } = (await request.json().catch(() => ({}))) as { password?: unknown };
  const response = await upstream('/auth/delete-account', { method: 'POST', body: JSON.stringify({ password }), token, request });
  if (response.status === 204) {
    await clearSessionToken();
    return new Response(null, { status: 204 });
  }

  return new Response(await response.text(), {
    status: response.status,
    headers: { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' },
  });
}
