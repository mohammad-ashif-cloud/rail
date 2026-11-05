import type { LocationType, TrainCategory } from '@/lib/api/types';
import { CATEGORY_STYLES, LOCATION_COLORS, LOCATION_SYMBOLS } from './categories';

/**
 * Train-front pictogram as SVG markup: the single source for map sprites (rasterised once per
 * category × position type × state), the legend and the panel lists.
 */

/** Logical icon size in CSS pixels (square). */
export const ICON_SIZE = 36;

const OUTLINE = '#050a16';
// Body geometry in a 24 × 28 box, scaled up around its centre to fill most of the icon.
const BODY = 'M6 3.4C9.6 1.2 14.4 1.2 18 3.4C19.9 4.6 20.5 6.4 20.5 8.6V19.8C20.5 21.6 19.1 23 17.3 23H6.7C4.9 23 3.5 21.6 3.5 19.8V8.6C3.5 6.4 4.1 4.6 6 3.4Z';
const SKIRT = 'M5.6 23H18.4L20 26.2H4Z';
const WINDOW = 'M7 7.6C10.3 6.1 13.7 6.1 17 7.6L16.5 12.2C13.5 13 10.5 13 7.5 12.2Z';
const GLINT = 'M8.2 8.4C9.6 7.8 10.9 7.5 12.2 7.4L10.4 11.6C9.6 11.5 8.8 11.4 8 11.2Z';
const STRIPE = 'M3.5 14.6H20.5V16H3.5Z';
const BODY_TRANSFORM = 'translate(18 18.6) scale(1.25) translate(-12 -13.7)';
const BADGE = { cx: 29.6, cy: 7.4, r: 5.8, inner: 3.9 };

export interface TrainIconOptions {
  category: TrainCategory;
  /** null draws the train without a status badge (category legend). */
  location: LocationType | null;
  selected?: boolean;
  /** Raster scale: the SVG's pixel size is ICON_SIZE × pixelRatio. */
  pixelRatio?: number;
}

function badge(location: LocationType): string {
  const { cx, cy, r, inner } = BADGE;
  const color = LOCATION_COLORS[location];
  const base = `<circle cx="${cx}" cy="${cy}" r="${r}" fill="${OUTLINE}" stroke="rgba(255,255,255,0.7)" stroke-width="0.7"/>`;
  switch (LOCATION_SYMBOLS[location]) {
    case 'solid':
      return `${base}<circle cx="${cx}" cy="${cy}" r="${inner}" fill="${color}" data-symbol="solid"/>`;
    case 'half':
      return (
        `${base}<circle cx="${cx}" cy="${cy}" r="${inner - 0.5}" fill="none" stroke="${color}" stroke-width="1.1" data-symbol="half"/>` +
        `<path d="M${cx} ${cy - inner + 0.5}A${inner - 0.5} ${inner - 0.5} 0 0 0 ${cx} ${cy + inner - 0.5}Z" fill="${color}"/>`
      );
    case 'clock':
      return (
        `${base}<circle cx="${cx}" cy="${cy}" r="${inner - 0.5}" fill="none" stroke="${color}" stroke-width="1.1" data-symbol="clock"/>` +
        `<path d="M${cx} ${cy - 2.2}V${cy}H${cx + 1.8}" fill="none" stroke="${color}" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/>`
      );
    case 'question':
      return (
        `${base}<circle cx="${cx}" cy="${cy}" r="${inner}" fill="${color}" data-symbol="question"/>` +
        `<text x="${cx}" y="${cy + 2.4}" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-size="6.6" font-weight="700" fill="#f8fafc">?</text>`
      );
  }
}

export function trainIconSvg({ category, location, selected = false, pixelRatio = 1 }: TrainIconOptions): string {
  const fill = CATEGORY_STYLES[category].color;
  const px = ICON_SIZE * pixelRatio;
  const shadow = selected
    ? `<feDropShadow dx="0" dy="0" stdDeviation="1.8" flood-color="${fill}" flood-opacity="0.95"/>`
    : '<feDropShadow dx="0" dy="1.2" stdDeviation="1.2" flood-color="#000" flood-opacity="0.65"/>';
  const edge = selected ? '#ffffff' : OUTLINE;
  return (
    `<svg xmlns="http://www.w3.org/2000/svg" width="${px}" height="${px}" viewBox="0 0 ${ICON_SIZE} ${ICON_SIZE}" data-category="${category}" data-location="${location ?? 'none'}">` +
    `<defs><filter id="s" x="-40%" y="-40%" width="180%" height="180%">${shadow}</filter></defs>` +
    `<g transform="${BODY_TRANSFORM}" filter="url(#s)">` +
    `<path d="${SKIRT}" fill="#0b1220" stroke="${edge}" stroke-width="1.4" stroke-linejoin="round"/>` +
    `<path d="${BODY}" fill="${fill}" stroke="${edge}" stroke-width="${selected ? 2 : 1.6}" stroke-linejoin="round"/>` +
    '</g>' +
    `<g transform="${BODY_TRANSFORM}">` +
    // Light inner rim keeps dark category colours readable on the dark map.
    `<path d="${BODY}" fill="none" stroke="rgba(255,255,255,0.55)" stroke-width="0.6" transform="translate(12 12.6) scale(0.9) translate(-12 -12.6)"/>` +
    `<path d="${STRIPE}" fill="rgba(255,255,255,0.3)"/>` +
    `<path d="${WINDOW}" fill="#0b1324" stroke="rgba(255,255,255,0.4)" stroke-width="0.5"/>` +
    `<path d="${GLINT}" fill="rgba(255,255,255,0.18)"/>` +
    '<circle cx="7.8" cy="18.9" r="1.25" fill="#fff7d6"/><circle cx="16.2" cy="18.9" r="1.25" fill="#fff7d6"/>' +
    '</g>' +
    (location ? badge(location) : '') +
    '</svg>'
  );
}

/** Sprite id understood by {@link parseTrainIconId}; one image per category × position type × state. */
export function trainIconId(category: TrainCategory, location: LocationType | null, selected = false): string {
  return `rv-train:${category}:${location ?? 'none'}${selected ? ':sel' : ''}`;
}

export function parseTrainIconId(id: string): Required<Omit<TrainIconOptions, 'pixelRatio'>> | null {
  const m = /^rv-train:([a-z_]+):([a-z]+)(:sel)?$/.exec(id);
  if (!m || !(m[1] in CATEGORY_STYLES) || !(m[2] === 'none' || m[2] in LOCATION_SYMBOLS)) return null;
  return { category: m[1] as TrainCategory, location: m[2] === 'none' ? null : (m[2] as LocationType), selected: Boolean(m[3]) };
}

const dataUrls = new Map<string, string>();

/** Cached data URL for `<img>` use (legend, lists). */
export function trainIconDataUrl(category: TrainCategory, location: LocationType | null, selected = false): string {
  const id = trainIconId(category, location, selected);
  let url = dataUrls.get(id);
  if (!url) {
    url = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(trainIconSvg({ category, location, selected }))}`;
    dataUrls.set(id, url);
  }
  return url;
}

/** Rasterises an icon for MapLibre (browser only). */
export async function loadTrainIcon(options: TrainIconOptions): Promise<HTMLImageElement> {
  const img = new Image(ICON_SIZE * (options.pixelRatio ?? 1), ICON_SIZE * (options.pixelRatio ?? 1));
  img.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(trainIconSvg(options))}`;
  await img.decode();
  return img;
}

/** Just the position-status badge, for the legend and badges (data URL). */
export function locationSymbolDataUrl(location: LocationType): string {
  const id = `rv-status:${location}`;
  let url = dataUrls.get(id);
  if (!url) {
    const { cx, cy, r } = BADGE;
    const box = `${cx - r - 0.5} ${cy - r - 0.5} ${2 * r + 1} ${2 * r + 1}`;
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${box}" data-location="${location}">${badge(location)}</svg>`;
    url = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;
    dataUrls.set(id, url);
  }
  return url;
}
