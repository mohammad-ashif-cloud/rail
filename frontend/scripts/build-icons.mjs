// Renders the app icons from public/icons/icon.svg and icon-maskable.svg: PWA manifest + Apple touch icon.
// Run after changing the SVGs: `node scripts/build-icons.mjs`. The PNGs are committed.
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import sharp from 'sharp';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const dir = join(root, 'public', 'icons');
const svg = (name) => readFileSync(join(dir, name), 'utf8');
const render = (source, size, target) => sharp(Buffer.from(source), { density: 384 }).resize(size, size).png().toFile(target);

for (const [source, target, size] of [
  ['icon.svg', 'icon-192.png', 192],
  ['icon.svg', 'icon-512.png', 512],
  ['icon-maskable.svg', 'icon-maskable-512.png', 512],
  ['icon-maskable.svg', 'apple-touch-icon.png', 180],
]) {
  await render(svg(source), size, join(dir, target));
  console.log(`${target} (${size}px)`);
}

