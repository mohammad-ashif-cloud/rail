import { describe, expect, it } from 'vitest';
import { TEST_STOPS, futureStatus, liveStatus, reportedStatus } from '@/test/journeyFixtures';
import { clock, currentIndex, displayState, progressLabel, scheduledTimes, timelineRows, visibleRows } from './timeline';

describe('timeline display rules', () => {
  it('shows passage as confirmed only when the provider reported it', () => {
    const rows = timelineRows(TEST_STOPS, reportedStatus('2026-11-02'));
    expect(rows.map((r) => r.display)).toEqual(['passed', 'current', 'upcoming', 'upcoming']);
  });

  it('never shows timetable progress as passed or current', () => {
    const live = liveStatus({ stops: liveStatus().stops.map((s, i) => ({ ...s, state: i === 0 ? 'passed' : i === 1 ? 'current' : 'upcoming' })) });
    const rows = timelineRows(TEST_STOPS, live);
    expect(rows.map((r) => r.display)).toEqual(['due-passed', 'due-current', 'upcoming', 'upcoming']);
    // Even if a stop claims confirmation, a "none" basis means no running data.
    expect(displayState({ ...live.stops[0], confirmed: true }, 'none')).toBe('scheduled');
  });

  it('is all scheduled for a future date and while nothing is loaded', () => {
    expect(timelineRows(TEST_STOPS, futureStatus('2026-12-01')).every((r) => r.display === 'scheduled')).toBe(true);
    expect(timelineRows(TEST_STOPS, null).every((r) => r.display === 'scheduled' && r.journey === null)).toBe(true);
  });

  it('keeps the current pass-through point and the segment end visible in the halts-only list', () => {
    const live = liveStatus({
      stops: liveStatus().stops.map((s, i) => ({ ...s, state: i < 2 ? 'passed' : i === 2 ? 'current' : 'upcoming' })),
      segment: { from: 'TPAS', to: 'TCCC' },
    });
    const rows = timelineRows(TEST_STOPS, live);
    expect(currentIndex(rows)).toBe(2);
    expect(visibleRows(rows, false, 'TCCC').map((r) => r.stop.station?.code)).toEqual(['TAAA', 'TBBB', 'TPAS', 'TCCC']);
    expect(visibleRows(timelineRows(TEST_STOPS, null), false, null).map((r) => r.stop.station?.code)).toEqual(['TAAA', 'TBBB', 'TCCC']);
  });

  it('formats IST times with a day offset after midnight', () => {
    expect(clock('2026-11-02T23:00:00+05:30', '2026-11-02')).toEqual({ time: '23:00', dayOffset: 0 });
    expect(clock('2026-11-03T00:30:00+05:30', '2026-11-02')).toEqual({ time: '00:30', dayOffset: 1 });
    // 19:00 UTC on 2 Nov is 00:30 IST on 3 Nov.
    expect(clock('2026-11-02T19:00:00Z', '2026-11-02')).toEqual({ time: '00:30', dayOffset: 1 });
    expect(clock(null, '2026-11-02')).toBeNull();
  });

  it('falls back to the route clock times and day numbers while the status loads', () => {
    const [row] = timelineRows([{ ...TEST_STOPS[1], day: 2 }], null);
    expect(scheduledTimes(row, '2026-11-02')).toEqual({ arrival: { time: '11:00', dayOffset: 1 }, departure: { time: '11:10', dayOffset: 1 } });
  });

  it('labels progress by its basis and hides it when there is none', () => {
    expect(progressLabel(liveStatus())).toBe('Timetable progress');
    expect(progressLabel(reportedStatus('2026-11-02'))).toBe('Route progress to the last reported station');
    expect(progressLabel(futureStatus('2026-12-01'))).toBeNull();
  });

  it('never pairs a stop with status from a different timetable (same sequence, other station)', () => {
    const live = reportedStatus('2026-11-02');
    live.stops[2] = { ...live.stops[2], station_code: 'TNEW' }; // current timetable has another station at #3
    const rows = timelineRows(TEST_STOPS, live);
    expect(rows[2].journey).toBeNull();
    expect(rows[2].display).toBe('scheduled');
    expect(rows[1].journey?.station_code).toBe('TBBB');
  });
});
