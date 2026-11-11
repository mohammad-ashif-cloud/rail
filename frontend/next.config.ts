import type { NextConfig } from 'next';
import { mapOrigins } from './src/lib/map/config';

// In production nginx sends these simple headers itself (infra/nginx/snippets/security-headers.conf) and hides Next's
// copies; the values must stay identical (checked by backend/tests/Unit/NginxConfigTest.php). The CSP comes only from here.
const securityHeaders = [
  { key: 'X-Content-Type-Options', value: 'nosniff' },
  { key: 'X-Frame-Options', value: 'DENY' },
  { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
  { key: 'Permissions-Policy', value: 'camera=(), microphone=(), geolocation=(self)' },
  {
    key: 'Content-Security-Policy',
    value: [
      "default-src 'self'",
      // Next.js inline bootstrap scripts; dev additionally needs eval for React Refresh.
      `script-src 'self' 'unsafe-inline'${process.env.NODE_ENV === 'development' ? " 'unsafe-eval'" : ''}`,
      "style-src 'self' 'unsafe-inline'",
      "img-src 'self' data: blob:",
      "font-src 'self'",
      // API calls go through the same-origin proxy (src/app/api/data); basemap tiles and glyphs come from
      // OpenFreeMap by default (src/lib/map/config.ts).
      `connect-src 'self' ${mapOrigins().join(' ')}`.trim(),
      "worker-src 'self' blob:",
      "frame-ancestors 'none'",
      "base-uri 'self'",
      "form-action 'self'",
    ].join('; '),
  },
];

const nextConfig: NextConfig = {
  cacheComponents: true,
  partialPrefetching: true,
  output: 'standalone',
  poweredByHeader: false,
  // Development only: the Android emulator reaches `next dev` as 10.0.2.2 (the app's website tabs, docs/android-app.md).
  // Without this the dev server refuses its hot-reload socket and the pages never hydrate. No effect on production.
  allowedDevOrigins: ['10.0.2.2'],
  reactStrictMode: true,
  async headers() {
    return [
      { source: '/:path*', headers: securityHeaders },
      // The service worker must be re-checked on every visit so a new version is picked up.
      { source: '/sw.js', headers: [{ key: 'Cache-Control', value: 'no-cache' }] },
    ];
  },
};

export default nextConfig;
