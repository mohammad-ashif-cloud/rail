import { describe, expect, it } from 'vitest';
import { addDays, addMonths, clampDate, formatJourneyDate, formatLongDate, isIsoDate, monthGrid, relativeDay } from './dates';

describe('journey dates', () => {
  it('formats as DD MMM YYYY', () => {
    expect(formatJourneyDate('2026-11-02')).toBe('02 Nov 2026');
    expect(formatJourneyDate('2027-01-31')).toBe('31 Jan 2027');
    expect(formatLongDate('2026-11-02')).toBe('Monday, 2 November 2026');
  });

  it('adds days across month and year ends', () => {
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01');
    expect(addDays('2026-03-01', -1)).toBe('2026-02-28');
    expect(addDays('2028-03-01', -1)).toBe('2028-02-29');
  });

  it('adds months, clamping to the month length', () => {
    expect(addMonths('2026-01-31', 1)).toBe('2026-02-28');
    expect(addMonths('2026-11-15', -12)).toBe('2025-11-15');
    expect(addMonths('2026-12-10', 1)).toBe('2027-01-10');
  });

  it('validates real calendar dates only', () => {
    expect(isIsoDate('2026-02-28')).toBe(true);
    expect(isIsoDate('2026-02-30')).toBe(false);
    expect(isIsoDate('02-11-2026')).toBe(false);
  });

  it('builds a 6-week grid starting on Sunday with neighbouring days', () => {
    const grid = monthGrid(2026, 10); // November 2026 starts on a Sunday
    expect(grid).toHaveLength(6);
    expect(grid[0][0]).toEqual({ iso: '2026-11-01', inMonth: true });
    expect(grid[4][1]).toEqual({ iso: '2026-11-30', inMonth: true });
    expect(grid[4][2]).toEqual({ iso: '2026-12-01', inMonth: false });
    const feb = monthGrid(2026, 1);
    expect(feb[0][0]).toEqual({ iso: '2026-02-01', inMonth: true });
  });

  it('classifies past / today / future and clamps to the API range', () => {
    expect(relativeDay('2026-11-01', '2026-11-02')).toBe('past');
    expect(relativeDay('2026-11-02', '2026-11-02')).toBe('today');
    expect(relativeDay('2027-03-01', '2026-11-02')).toBe('future');
    expect(clampDate('1999-05-01')).toBe('2000-01-01');
    expect(clampDate('2100-01-01')).toBe('2099-12-31');
  });
});
