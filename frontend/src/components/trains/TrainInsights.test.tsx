import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Punctuality } from '@/lib/api/types';
import { useProvider } from '@/lib/api/useProvider';
import { TEST_STOPS } from '@/test/journeyFixtures';

const get = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api/client', () => ({ api: { get } }));

import { CoachCard, PunctualityCard, TravelTools } from './TrainInsights';

const meta = (status = 'ok') => ({
  status,
  provider: { key: 'railradar', name: 'RailRadar API', is_demo: false },
  fetched_at: '2026-11-02T06:00:00Z',
  notice: 'Test notice.',
  verified_mapping: true,
  message: status === 'ok' ? null : 'RailRadar has no data for this request.',
});

const responses: Record<string, unknown> = {
  '/punctuality': {
    summary: { average_arrival_delay_minutes: 33, average_departure_delay_minutes: 37, punctuality_percent: 14.3, max_delay_station: { code: 'TBBB', name: 'Test Station TBBB', delay_minutes: 53 } },
    stations: [{ sequence: 1, code: 'TAAA', name: 'Test Station TAAA', day: 1, scheduled_arrival: null, scheduled_departure: '10:00', average_arrival_delay_minutes: 0, average_departure_delay_minutes: 7 }],
    basis: 'NTES 7-day rolling statistics',
  },
  '/coaches': {
    station: null,
    reversal: null,
    total_coaches: 3,
    formation: 'ENG-B1-SLRD',
    coaches: [
      { position: 1, code: 'ENG', class_type: 'LOCO', class_name: 'Locomotive Engine', category: 'loco', is_extra: false },
      { position: 2, code: 'B1', class_type: '3A', class_name: 'AC 3 Tier', category: '3a', is_extra: false },
      { position: 3, code: 'SLRD', class_type: 'SLRD', class_name: 'Guard van', category: 'slrd', is_extra: false },
    ],
  },
  '/seats': {
    train_number: '90001',
    train_name: 'Test Express',
    class_code: '3A',
    quota_code: 'GN',
    generated_at: null,
    calendar: [
      { date: '2026-11-03', status: 'AVAILABLE-0042', status_code: 'AVAILABLE', is_available: true, available_seats: 42, waitlist_number: null, waitlist_type: null },
      { date: '2026-11-04', status: 'REGRET/GNWL272', status_code: 'REGRET', is_available: false, available_seats: null, waitlist_number: null, waitlist_type: null },
    ],
  },
  '/fare': { train_number: '90001', train_name: 'Test Express', distance_km: 80, currency: 'INR', total_fare: 3165, breakdown: { base_fare: 1820, catering_charge: 400, tatkal_fare: 0 }, generated_at: null },
};

beforeEach(() => {
  get.mockReset();
  get.mockImplementation((url: string) => {
    const key = Object.keys(responses).find((k) => url.endsWith(k));
    return Promise.resolve({ data: key ? { data: responses[key], meta: meta() } : { data: null, meta: meta('not_found') } });
  });
});

function PunctualityFromApi() {
  return <PunctualityCard state={useProvider<Punctuality>('/trains/90001/punctuality')} />;
}

function setup() {
  return render(
    <>
      <PunctualityFromApi />
      <CoachCard trainNumber="90001" stops={TEST_STOPS} />
      <TravelTools trainNumber="90001" stops={TEST_STOPS} schedule={null} today="2026-11-02" />
    </>,
  );
}

describe('TrainInsights', () => {
  it('shows punctuality from the provider with its basis', async () => {
    setup();
    const card = screen.getByRole('region', { name: 'Punctuality' });
    await waitFor(() => expect(within(card).getByText('14.3%')).toBeInTheDocument());
    expect(within(card).getByText('33m late')).toBeInTheDocument();
    expect(within(card).getByText(/53m late at Test Station TBBB/)).toBeInTheDocument();
    expect(within(card).getByText(/Test notice\./)).toBeInTheDocument();
  });

  it('shows the coach order and asks per station', async () => {
    setup();
    const card = screen.getByRole('region', { name: 'Coach position' });
    await waitFor(() => expect(within(card).getByRole('list', { name: /3 coaches/ })).toBeInTheDocument());
    expect(within(card).getAllByRole('listitem').map((li) => li.textContent)).toEqual(['ENG', 'B1', 'SLRD']);
    fireEvent.change(within(card).getByRole('combobox'), { target: { value: 'TBBB' } });
    expect(get).toHaveBeenLastCalledWith('/trains/90001/coaches', expect.objectContaining({ params: { station: 'TBBB' } }));
  });

  it('checks seat availability and fare only on request, with the chosen journey', async () => {
    setup();
    const tool = screen.getByRole('region', { name: 'Seat availability and fare' });
    expect(get.mock.calls.some(([url]) => String(url).endsWith('/seats'))).toBe(false);

    // Destinations follow the origin: TCCC is the only halt after TBBB.
    fireEvent.change(within(tool).getByLabelText('From'), { target: { value: 'TBBB' } });
    expect(within(tool).getByLabelText('To')).toHaveValue('TCCC');
    fireEvent.change(within(tool).getByLabelText('Class'), { target: { value: '3A' } });

    await act(async () => fireEvent.click(within(tool).getByRole('button', { name: 'Seats' })));
    expect(get).toHaveBeenLastCalledWith(
      '/trains/90001/seats',
      expect.objectContaining({ params: { from: 'TBBB', to: 'TCCC', date: '2026-11-03', class: '3A', quota: 'GN' } }),
    );
    await waitFor(() => expect(within(tool).getByText('42 available')).toBeInTheDocument());
    expect(within(tool).getByText('No more bookings')).toBeInTheDocument();

    await act(async () => fireEvent.click(within(tool).getByRole('button', { name: 'Fare' })));
    await waitFor(() => expect(within(tool).getByText('₹3,165')).toBeInTheDocument());
    expect(within(tool).getByText('Catering charge')).toBeInTheDocument();
    expect(within(tool).queryByText('Tatkal fare')).not.toBeInTheDocument(); // zero amounts are left out
  });

  it('explains when the provider has nothing', async () => {
    delete responses['/punctuality'];
    setup();
    const card = screen.getByRole('region', { name: 'Punctuality' });
    await waitFor(() => expect(within(card).getByText('No recent punctuality statistics for this train.')).toBeInTheDocument());
  });
});
