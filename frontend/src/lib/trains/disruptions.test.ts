import { describe, expect, it } from 'vitest';
import type { Disruption } from '@/lib/api/types';
import { disruptionDetail, disruptionLabel, disruptionTone } from './disruptions';

const base: Disruption = {
  number: '90001',
  name: 'Test Express',
  type: null,
  journey_date: '2026-11-02',
  source: null,
  destination: null,
  primary_type: 'CANCELLED',
  running_status: null,
  message: 'Train is cancelled',
  exceptions: [],
  rescheduled: null,
  partially_cancelled: null,
  diverted: null,
  updated_at: null,
};

describe('disruption text', () => {
  it('labels and ranks exception types', () => {
    expect(disruptionLabel('PARTIALLY_CANCELLED')).toBe('Partially cancelled');
    expect(disruptionLabel('SOMETHING_NEW')).toBe('Service change');
    expect(disruptionTone('CANCELLED')).toBe('danger');
    expect(disruptionTone('DIVERTED')).toBe('warn');
  });

  it('describes what the provider reported, and nothing more', () => {
    expect(disruptionDetail(base)).toBe('Train is cancelled');
    expect(
      disruptionDetail({ ...base, rescheduled: { station: { code: 'TAAA', name: 'Test A' }, new_departure_time: '01:30', new_departure_date: '02-Nov', delay_minutes: 510 } }),
    ).toBe('New departure from Test A 01:30 on 02-Nov (510 min later).');
    expect(
      disruptionDetail({ ...base, partially_cancelled: { change: 'SOURCE', cancelled_from: 'TAAA', cancelled_to: 'TBBB', new_station: 'TBBB', short_originated: true, short_terminated: false } }),
    ).toBe('Starts from TBBB instead of TAAA.');
    expect(
      disruptionDetail({ ...base, diverted: { from: { code: 'TAAA', name: null }, to: { code: 'TCCC', name: 'Test C' }, distance_km: 20, skipped_station_codes: ['TBBB'], via: [] } }),
    ).toBe('Diverted between TAAA and Test C. Skips TBBB.');
  });
});
