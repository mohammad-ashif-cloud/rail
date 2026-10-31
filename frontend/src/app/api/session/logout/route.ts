import { clearSessionToken, forbidden, getSessionToken, isSameOrigin, upstream } from '@/lib/session';

export async function POST(request: Request) {
  if (!isSameOrigin(request)) return forbidden();
  const token = await getSessionToken();
  if (token) await upstream('/auth/logout', { method: 'POST', token, request });
  await clearSessionToken();
  return new Response(null, { status: 204 });
}
