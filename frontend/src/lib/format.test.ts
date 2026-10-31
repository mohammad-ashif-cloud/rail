import { describe, expect, it } from 'vitest';
import { formatAge, formatDelay, formatDuration, formatLocalTime, todayInIndia } from './format';

describe('format helpers', () => {
  it('formats durations', () => {
    expect(formatDuration(null)).toBe('—');
    expect(formatDuration(45)).toBe('45m');
    expect(formatDuration(120)).toBe('2h');
    expect(formatDuration(950)).toBe('15h 50m');
  });

  it('never invents a delay', () => {
    expect(formatDelay(null)).toBe('Not reported');
    expect(formatDelay(undefined)).toBe('Not reported');
    expect(formatDelay(0)).toBe('On time');
    expect(formatDelay(75)).toBe('1h 15m late');
    expect(formatDelay(-5)).toBe('5m early');
  });

  it('formats data age', () => {
    expect(formatAge(null)).toBe('—');
    expect(formatAge(30)).toBe('30s ago');
    expect(formatAge(600)).toBe('10 min ago');
    expect(formatAge(7200)).toBe('2 h ago');
  });

  it('shows times in IST regardless of the browser timezone', () => {
    expect(formatLocalTime('2026-10-31T05:30:00Z')).toBe('11:00');
    expect(formatLocalTime(null)).toBe('—');
    expect(formatLocalTime('garbage')).toBe('—');
  });

  it('computes the IST calendar date', () => {
    // 20:00 UTC on 31 Oct is already 1 Nov in India.
    expect(todayInIndia(new Date('2026-10-31T20:00:00Z'))).toBe('2026-11-01');
  });
});
