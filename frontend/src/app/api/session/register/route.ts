import { forbidden, isSameOrigin, setSessionToken, upstream } from '@/lib/session';

export async function POST(request: Request) {
  if (!isSameOrigin(request)) return forbidden();
  const body = await request.json().catch(() => ({}));
  const response = await upstream('/auth/register', {
    method: 'POST',
    body: JSON.stringify({ name: body.name, email: body.email, password: body.password, device_name: 'web' }),
    request,
  });
  const json = await response.json().catch(() => null);
  if (!response.ok || !json?.data?.token) return Response.json(json, { status: response.status });

  await setSessionToken(json.data.token);
  return Response.json({ data: { user: json.data.user } }, { status: 201 });
}
