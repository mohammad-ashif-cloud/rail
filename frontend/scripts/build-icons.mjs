// Renders the app icons from public/icons/icon.svg and icon-maskable.svg: PWA manifest + Apple touch icon, and the
// Android app's launcher icons (mobile/android, legacy square/round plus the adaptive-icon foreground).
// Run after changing the SVGs: `node scripts/build-icons.mjs`. The PNGs are committed.
import { existsSync, readFileSync } from 'node:fs';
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

const res = join(root, 'mobile', 'android', 'app', 'src', 'main', 'res');
if (existsSync(res)) {
  const maskable = svg('icon-maskable.svg');
  // Round legacy icon: the full-bleed artwork clipped to a circle.
  const round = maskable.replace('<rect width="512" height="512"', '<circle cx="256" cy="256" r="256"');
  // Adaptive foreground: the glyph alone on transparency, inside the 66/108 safe zone (background is a drawable).
  const glyph = maskable.match(/<g fill="none"[\s\S]*?<\/g>/)[0];
  const foreground = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 108 108"><g transform="translate(32 32) scale(1.8333)">${glyph}</g></svg>`;
  const densities = { mdpi: 1, hdpi: 1.5, xhdpi: 2, xxhdpi: 3, xxxhdpi: 4 };
  for (const [density, scale] of Object.entries(densities)) {
    const folder = join(res, `mipmap-${density}`);
    await render(svg('icon.svg'), 48 * scale, join(folder, 'ic_launcher.png'));
    await render(round, 48 * scale, join(folder, 'ic_launcher_round.png'));
    await render(foreground, 108 * scale, join(folder, 'ic_launcher_foreground.png'));
  }
  console.log('Android launcher icons (5 densities)');
}
