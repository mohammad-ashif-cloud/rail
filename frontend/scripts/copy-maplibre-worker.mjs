// Copies MapLibre's web worker next to the app so it is served from our own origin.
//
// MapLibre 6 loads its worker relative to its own module URL, which does not survive bundling.
// The map sets the worker URL to /vendor/maplibre/maplibre-gl-worker.mjs instead (see src/lib/map/config.ts).
// Runs before `dev` and `build`; the copied file is git-ignored.
import { copyFileSync, mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const pkgDir = dirname(require.resolve('maplibre-gl/package.json'));
const outDir = join(dirname(fileURLToPath(import.meta.url)), '..', 'public', 'vendor', 'maplibre');

mkdirSync(outDir, { recursive: true });
copyFileSync(join(pkgDir, 'dist', 'maplibre-gl-worker.mjs'), join(outDir, 'maplibre-gl-worker.mjs'));
