import { describe, expect, it } from 'vitest';
import { isActive, NAV_ITEMS } from './nav';

describe('navigation', () => {
  it('has the product sections in order', () => {
    expect(NAV_ITEMS.map((i) => i.label)).toEqual(['Live Radar', 'Trains', 'Stations', 'Routes', 'Disruptions', 'PNR', 'On-board', 'Cell towers', 'About']);
  });

  it('matches active sections including nested pages', () => {
    expect(isActive('/', '/')).toBe(true);
    expect(isActive('/trains', '/')).toBe(false);
    expect(isActive('/trains/12951', '/trains')).toBe(true);
    expect(isActive('/trainsx', '/trains')).toBe(false);
  });
});
