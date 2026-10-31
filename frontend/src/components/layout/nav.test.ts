import { describe, expect, it } from 'vitest';
import { isActive, NAV_ITEMS } from './nav';

describe('navigation', () => {
  it('has the five product sections in order', () => {
    expect(NAV_ITEMS.map((i) => i.label)).toEqual(['Live Radar', 'Trains', 'Stations', 'Routes', 'About']);
  });

  it('matches active sections including nested pages', () => {
    expect(isActive('/', '/')).toBe(true);
    expect(isActive('/trains', '/')).toBe(false);
    expect(isActive('/trains/12951', '/trains')).toBe(true);
    expect(isActive('/trainsx', '/trains')).toBe(false);
  });
});
