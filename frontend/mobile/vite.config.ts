import { defineConfig, loadEnv, type Plugin } from 'vite';
import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';

/**
 * Web bundle of the Android app (Capacitor): the On-board screens only, served from the APK so they work offline
 * without a service worker. Shared code comes from ../src; the website itself stays a Next.js app.
 *
 *   npm run mobile:build              production API (RAILVERSE_API_BASE_URL must be set, HTTPS)
 *   npm run mobile:build:emulator     backend on the development PC, seen from the emulator as 10.0.2.2
 */
/**
 * Debug targets talking to the backend on the development PC (plain HTTP is allowed for these hosts in debug builds
 * only, see android/app/src/debug/res/xml/network_security_config.xml).
 *   emulator: the PC is 10.0.2.2 from the Android emulator
 *   device:   a phone over USB with `adb reverse tcp:8080 tcp:8080`
 * (The native Android project and its build commands were removed, see docs/android-app.md.)
 */
const DEV_TARGETS: Record<string, { api: string; site: string }> = {
  emulator: { api: 'http://10.0.2.2:8080/api/v1', site: 'http://10.0.2.2:3000' },
  device: { api: 'http://localhost:8080/api/v1', site: 'http://localhost:3000' },
};

export default defineConfig(({ mode }) => {
  const env = { ...loadEnv(mode, fileURLToPath(new URL('.', import.meta.url)), ''), ...process.env };
  const apiBase = (env.RAILVERSE_API_BASE_URL ?? DEV_TARGETS[mode]?.api)?.replace(/\/$/, '');
  if (!apiBase) throw new Error('Set RAILVERSE_API_BASE_URL (for example https://example.com/api/v1) to build the app.');
  if (mode === 'production' && !apiBase.startsWith('https://')) throw new Error('The release app must use an HTTPS API.');
  const siteUrl = (env.RAILVERSE_SITE_URL ?? DEV_TARGETS[mode]?.site ?? new URL(apiBase).origin).replace(/\/$/, '');

  return {
    root: fileURLToPath(new URL('.', import.meta.url)),
    base: './',
    plugins: [react(), contentSecurityPolicy(new URL(apiBase).origin)],
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('../src', import.meta.url)),
        // OnboardApp's website-only "Find your train" link; the app never renders it.
        'next/link': fileURLToPath(new URL('./src/next-link.tsx', import.meta.url)),
      },
    },
    // Shared modules read Next.js-style variables; these are their values inside the app.
    define: {
      'process.env.RAILVERSE_BROWSER_API_BASE': JSON.stringify(apiBase),
      'process.env.API_INTERNAL_URL': JSON.stringify(apiBase),
      'process.env.NEXT_PUBLIC_SITE_URL': JSON.stringify(siteUrl),
      'process.env.NEXT_PUBLIC_ENABLE_SW': JSON.stringify('false'),
    },
    build: {
      outDir: 'dist',
      emptyOutDir: true,
      rollupOptions: {
        // Next.js 'use client' directives are meaningless here.
        onwarn(warning, warn) {
          if (warning.code !== 'MODULE_LEVEL_DIRECTIVE') warn(warning);
        },
      },
    },
  };
});

function contentSecurityPolicy(apiOrigin: string): Plugin {
  return {
    name: 'railverse-csp',
    transformIndexHtml: (html) =>
      html.replace(
        '%CSP%',
        [
          "default-src 'self'",
          "script-src 'self'",
          "style-src 'self' 'unsafe-inline'",
          "img-src 'self' data: blob:",
          "font-src 'self' data:",
          `connect-src 'self' ${apiOrigin}`,
          "base-uri 'self'",
        ].join('; '),
      ),
  };
}
