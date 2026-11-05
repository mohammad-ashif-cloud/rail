import { describe, expect, it } from 'vitest';
import type { RadarTrain, TrainCategory } from '@/lib/api/types';
import {
  CATEGORY_FILTERS,
  CATEGORY_STYLES,
  LOCATION_COLORS,
  LOCATION_SYMBOLS,
  TRAIN_CATEGORIES,
  categoryOf,
  countByFilter,
  filterKeyOf,
  filterTrains,
} from './categories';

const train = (number: string, category?: TrainCategory | string | null) => ({ train_number: number, category }) as RadarTrain;

/** WCAG relative luminance of a #rrggbb colour. */
function luminance(hex: string) {
  const [r, g, b] = [1, 3, 5].map((i) => {
    const c = parseInt(hex.slice(i, i + 2), 16) / 255;
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

describe('train category config', () => {
  it('styles every category with a distinct colour (other and unknown share the neutral grey)', () => {
    expect(TRAIN_CATEGORIES).toHaveLength(11);
    const colours = TRAIN_CATEGORIES.filter((c) => c !== 'other').map((c) => CATEGORY_STYLES[c].color.toLowerCase());
    expect(new Set(colours).size).toBe(colours.length);
    expect(CATEGORY_STYLES.other.color).toBe(CATEGORY_STYLES.unknown.color);
    for (const c of TRAIN_CATEGORIES) expect(CATEGORY_STYLES[c].color).toMatch(/^#[0-9a-f]{6}$/i);
  });

  it('keeps every marker colour readable on the dark map (≥ 3:1 graphics contrast)', () => {
    const background = luminance('#050a16');
    for (const c of TRAIN_CATEGORIES) {
      const ratio = (luminance(CATEGORY_STYLES[c].color) + 0.05) / (background + 0.05);
      expect(ratio, c).toBeGreaterThanOrEqual(3);
    }
  });

  it('gives each position type its own colour and its own symbol shape', () => {
    expect(new Set(Object.values(LOCATION_COLORS)).size).toBe(4);
    expect(new Set(Object.values(LOCATION_SYMBOLS)).size).toBe(4);
  });

  it('falls back to unknown for missing or unrecognised categories', () => {
    expect(categoryOf(train('90001', 'rajdhani'))).toBe('rajdhani');
    expect(categoryOf(train('90002'))).toBe('unknown');
    expect(categoryOf(train('90003', null))).toBe('unknown');
    expect(categoryOf(train('90004', 'hyperloop'))).toBe('unknown');
  });

  it('offers the requested filters, merging other and unknown', () => {
    expect(CATEGORY_FILTERS.map((f) => f.label)).toEqual([
      'Vande Bharat',
      'Rajdhani',
      'Shatabdi',
      'Duronto',
      'Garib Rath',
      'Sampark Kranti',
      'Superfast',
      'Express',
      'Passenger',
      'Other / Unknown',
    ]);
    expect(filterKeyOf('other')).toBe('other_unknown');
    expect(filterKeyOf('unknown')).toBe('other_unknown');
    expect(filterKeyOf('duronto')).toBe('duronto');
  });
});

describe('category filtering', () => {
  const trains = [
    train('90011', 'rajdhani'),
    train('90012', 'rajdhani'),
    train('90013', 'superfast'),
    train('90014', 'other'),
    train('90015'),
    train('90016', 'passenger'),
  ];

  it('counts only the trains actually present', () => {
    const counts = countByFilter(trains);
    expect(counts.rajdhani).toBe(2);
    expect(counts.superfast).toBe(1);
    expect(counts.passenger).toBe(1);
    expect(counts.other_unknown).toBe(2);
    expect(counts.vande_bharat).toBe(0);
    expect(Object.values(counts).reduce((a, b) => a + b, 0)).toBe(trains.length);
  });

  it('shows all trains when nothing is selected', () => {
    expect(filterTrains(trains, [])).toHaveLength(trains.length);
  });

  it('combines several selected categories', () => {
    expect(filterTrains(trains, ['rajdhani', 'passenger']).map((t) => t.train_number)).toEqual(['90011', '90012', '90016']);
    expect(filterTrains(trains, ['other_unknown']).map((t) => t.train_number)).toEqual(['90014', '90015']);
    expect(filterTrains(trains, ['vande_bharat'])).toEqual([]);
  });

  it('handles a large dataset quickly', () => {
    const categories = [...TRAIN_CATEGORIES, undefined];
    const many = Array.from({ length: 5000 }, (_, i) => train(`9${String(i).padStart(4, '0')}`, categories[i % categories.length]));
    const start = performance.now();
    const counts = countByFilter(many);
    const shown = filterTrains(many, ['rajdhani', 'superfast', 'other_unknown']);
    expect(performance.now() - start).toBeLessThan(100);
    expect(shown).toHaveLength(counts.rajdhani + counts.superfast + counts.other_unknown);
  });
});
