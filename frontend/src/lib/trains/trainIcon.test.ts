import { describe, expect, it } from 'vitest';
import { CATEGORY_STYLES, LOCATION_COLORS, TRAIN_CATEGORIES } from './categories';
import { ICON_SIZE, locationSymbolDataUrl, parseTrainIconId, trainIconDataUrl, trainIconId, trainIconSvg } from './trainIcon';

const parse = (svg: string) => new DOMParser().parseFromString(svg, 'image/svg+xml').documentElement;

describe('train pictogram', () => {
  it('fills the body with the category colour, independent of the position type', () => {
    for (const location of ['reported', 'estimated', 'scheduled', 'unknown'] as const) {
      const svg = parse(trainIconSvg({ category: 'vande_bharat', location }));
      const fills = [...svg.querySelectorAll('path')].map((p) => p.getAttribute('fill'));
      expect(fills).toContain(CATEGORY_STYLES.vande_bharat.color);
      expect(svg.getAttribute('data-location')).toBe(location);
    }
  });

  it('draws a distinct status symbol in the position colour', () => {
    const symbols = (['reported', 'estimated', 'scheduled', 'unknown'] as const).map((location) => {
      const svg = parse(trainIconSvg({ category: 'express', location }));
      const marked = svg.querySelector('[data-symbol]')!;
      const colour = marked.getAttribute('fill') === 'none' ? marked.getAttribute('stroke') : marked.getAttribute('fill');
      expect(colour).toBe(LOCATION_COLORS[location]);
      return marked.getAttribute('data-symbol');
    });
    expect(symbols).toEqual(['solid', 'half', 'clock', 'question']);
  });

  it('omits the badge for legend glyphs', () => {
    const svg = parse(trainIconSvg({ category: 'rajdhani', location: null }));
    expect(svg.querySelector('[data-symbol]')).toBeNull();
    expect(svg.getAttribute('data-location')).toBe('none');
  });

  it('marks the selected state with a light outline and a category glow', () => {
    const normal = trainIconSvg({ category: 'duronto', location: 'reported' });
    const selected = trainIconSvg({ category: 'duronto', location: 'reported', selected: true });
    expect(normal).not.toContain('stroke="#ffffff"');
    expect(selected).toContain('stroke="#ffffff"');
    expect(selected).toContain(`flood-color="${CATEGORY_STYLES.duronto.color}"`);
  });

  it('scales the raster size with the pixel ratio', () => {
    const svg = parse(trainIconSvg({ category: 'shatabdi', location: 'reported', pixelRatio: 2 }));
    expect(svg.getAttribute('width')).toBe(String(ICON_SIZE * 2));
    expect(svg.getAttribute('viewBox')).toBe(`0 0 ${ICON_SIZE} ${ICON_SIZE}`);
  });

  it('round-trips sprite ids for every combination and rejects others', () => {
    for (const category of TRAIN_CATEGORIES) {
      for (const location of ['reported', 'estimated', 'scheduled', 'unknown', null] as const) {
        for (const selected of [false, true]) {
          expect(parseTrainIconId(trainIconId(category, location, selected))).toEqual({ category, location, selected });
        }
      }
    }
    expect(parseTrainIconId('rv-train:maglev:reported')).toBeNull();
    expect(parseTrainIconId('rv-train:rajdhani:gps')).toBeNull();
    expect(parseTrainIconId('airport')).toBeNull();
  });

  it('caches data URLs', () => {
    expect(trainIconDataUrl('garib_rath', 'estimated')).toBe(trainIconDataUrl('garib_rath', 'estimated'));
    expect(trainIconDataUrl('garib_rath', 'estimated')).toMatch(/^data:image\/svg\+xml/);
    expect(decodeURIComponent(locationSymbolDataUrl('scheduled'))).toContain('data-symbol="clock"');
  });
});
