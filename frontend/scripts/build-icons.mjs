// Renders the app icons (PWA manifest, Apple touch icon) from public/icons/icon.svg and icon-maskable.svg.
// Run once after changing the SVGs: `node scripts/build-icons.mjs`. The PNGs are committed.
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import sharp from 'sharp';

const dir = join(dirname(fileURLToPath(import.meta.url)), '..', 'public', 'icons');
const outputs = [
  ['icon.svg', 'icon-192.png', 192],
  ['icon.svg', 'icon-512.png', 512],
  ['icon-maskable.svg', 'icon-maskable-512.png', 512],
  ['icon-maskable.svg', 'apple-touch-icon.png', 180],
];

for (const [source, target, size] of outputs) {
  await sharp(readFileSync(join(dir, source)), { density: 384 }).resize(size, size).png().toFile(join(dir, target));
  console.log(`${target} (${size}px)`);
}
