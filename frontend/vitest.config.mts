import { defineConfig } from 'vitest/config';
import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';

export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  test: {
    environment: 'jsdom',
    setupFiles: ['./src/test/setup.ts'],
    include: ['src/**/*.test.{ts,tsx}', 'mobile/src/**/*.test.{ts,tsx}'],
    css: false,
    // jsdom + module loading can exceed the 5 s default on a busy Windows machine; real hangs still fail.
    testTimeout: 15_000,
  },
});
