import type { NextConfig } from 'next';
import { mapOrigins } from './src/lib/map/config';

const apiOrigin = (() => {
  try {
    return new URL(process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://localhost:8080/api/v1').origin;
  } catch {
    return 'http://localhost:8080';
  }
})();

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
      // Basemap tiles and glyphs (OpenFreeMap by default, see src/lib/map/config.ts).
      `connect-src 'self' ${apiOrigin} ${mapOrigins().join(' ')}`.trim(),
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
