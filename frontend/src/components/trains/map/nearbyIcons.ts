/**
 * Marker images for other trains, drawn on a canvas (no glyph server needed). The shape carries the
 * meaning, so colour is never the only cue: ▲ ahead, ▼ behind, ◆ opposite direction, ● alongside.
 * Solid = provider position; hollow = timetable projection.
 */

export const NEARBY_COLORS = {
  ahead: '#38bdf8',
  behind: '#fb923c',
  opposite: '#e879f9',
  level: '#cbd5e1',
} as const;

export type NearbyRelative = keyof typeof NEARBY_COLORS;
export const NEARBY_RELATIVES = Object.keys(NEARBY_COLORS) as NearbyRelative[];
export const NEARBY_STYLES = ['solid', 'hollow'] as const;

export function nearbyIconId(relative: NearbyRelative, style: 'solid' | 'hollow'): string {
  return `nb-${relative}-${style}`;
}

function shape(ctx: CanvasRenderingContext2D, relative: NearbyRelative, s: number) {
  const c = s / 2;
  const r = s * 0.36;
  ctx.beginPath();
  if (relative === 'ahead') {
    ctx.moveTo(c, c - r);
    ctx.lineTo(c + r, c + r * 0.75);
    ctx.lineTo(c - r, c + r * 0.75);
  } else if (relative === 'behind') {
    ctx.moveTo(c, c + r);
    ctx.lineTo(c + r, c - r * 0.75);
    ctx.lineTo(c - r, c - r * 0.75);
  } else if (relative === 'opposite') {
    ctx.moveTo(c, c - r);
    ctx.lineTo(c + r, c);
    ctx.lineTo(c, c + r);
    ctx.lineTo(c - r, c);
  } else {
    ctx.arc(c, c, r * 0.8, 0, Math.PI * 2);
  }
  ctx.closePath();
}

/** One marker image, or null when the browser has no 2D canvas (the map then shows plain circles). */
export function drawNearbyIcon(relative: NearbyRelative, style: 'solid' | 'hollow', pixelRatio = 2): ImageData | null {
  if (typeof document === 'undefined') return null;
  const size = 22 * pixelRatio;
  const canvas = document.createElement('canvas');
  canvas.width = size;
  canvas.height = size;
  let ctx: CanvasRenderingContext2D | null = null;
  try {
    ctx = canvas.getContext('2d');
  } catch {
    return null;
  }
  if (!ctx) return null;
  const color = NEARBY_COLORS[relative];
  ctx.lineJoin = 'round';
  shape(ctx, relative, size);
  ctx.lineWidth = 3 * pixelRatio;
  ctx.strokeStyle = '#050a16';
  ctx.stroke();
  if (style === 'solid') {
    ctx.fillStyle = color;
    ctx.fill();
  } else {
    ctx.fillStyle = 'rgba(5, 10, 22, 0.85)';
    ctx.fill();
    ctx.setLineDash([3 * pixelRatio, 2 * pixelRatio]);
    ctx.lineWidth = 1.6 * pixelRatio;
    ctx.strokeStyle = color;
    ctx.stroke();
  }
  return ctx.getImageData(0, 0, size, size);
}
