import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { LiveStatus } from '@/lib/api/types';
import { ApiError } from '@/lib/api/errors';
import { NEARBY_MIX, TEST_STOPS, futureStatus, liveStatus, nearbyResponse, reportedStatus } from '@/test/journeyFixtures';
import type { NearbyTrainsResponse } from '@/lib/api/types';
import type { JourneyMapProps } from './map/JourneyMap';
import { trainGeoJSON } from './map/journeyOverlays';

const get = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api/client', () => ({ api: { get } }));
const push = vi.hoisted(() => vi.fn());
vi.mock('next/navigation', () => ({ useRouter: () => ({ push }) }));
const mobile = vi.hoisted(() => ({ value: true }));
const phone = vi.hoisted(() => ({ value: false }));
vi.mock('@/lib/device', () => ({ useIsMobileDevice: () => mobile.value, useIsPhoneWidth: () => phone.value }));
const savePack = vi.hoisted(() => vi.fn());
vi.mock('@/lib/onboard/store', () => ({ savePack }));

// Stand-in for the MapLibre map (covered by JourneyMap.test.tsx): exposes the props the tracker passes.
vi.mock('next/dynamic', () => ({
  default: () =>
    function FakeMap({ rows, live, selected, flyToSelected, onSelect, track, nearby }: JourneyMapProps) {
      return (
        <div data-testid="map" data-selected={selected ?? ''} data-fly={String(flyToSelected)} data-train={trainGeoJSON(live).features.length} data-track={track?.length ?? 0} data-nearby={(nearby ?? []).map((t) => t.number).join(',')}>
          {rows.map((r) => (
            <button key={r.stop.sequence} type="button" onClick={() => onSelect(r.stop.sequence)}>
              {`map ${r.stop.station?.code}`}
            </button>
          ))}
        </div>
      );
    },
}));

import { JourneyTracker } from './JourneyTracker';

type Deferred = { resolve: (live: LiveStatus) => void; reject: (e: unknown) => void; signal: AbortSignal; date: string };
let pending: Deferred[] = [];
/** Provider-backed endpoints (schedule, track, disruptions, ...) by path suffix; others answer "disabled". */
let provider: Record<string, unknown> = {};
const disabled = { data: null, meta: { status: 'disabled', provider: { key: 'railradar', name: 'RailRadar API', is_demo: false }, fetched_at: null, notice: '', verified_mapping: true, message: 'The RailRadar data provider is not enabled.' } };
const liveCalls = () => get.mock.calls.filter(([url]) => String(url).endsWith('/live')).length;
const nearbyCalls = () => get.mock.calls.filter(([url]) => String(url).endsWith('/nearby-trains'));
/** Nearby-trains answers by journey date (default: none). */
let nearby: Record<string, NearbyTrainsResponse> = {};

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-11-02T06:00:00Z')); // 11:30 IST
  pending = [];
  provider = {};
  nearby = {};
  get.mockReset();
  get.mockImplementation((url: string, { params, signal }: { params: { date: string }; signal: AbortSignal }) => {
    if (url.endsWith('/nearby-trains')) {
      return Promise.resolve({ data: nearby[params.date] ?? nearbyResponse(params.date, []) });
    }
    if (!url.endsWith('/live')) {
      const key = Object.keys(provider).find((k) => url.endsWith(k));
      return Promise.resolve({ data: key ? { data: provider[key], meta: { ...disabled.meta, status: 'ok', message: null } } : disabled });
    }
    return new Promise((resolve, reject) =>
      pending.push({ resolve: (live) => resolve({ data: { data: live } }), reject, signal, date: params.date }),
    );
  });
  Element.prototype.scrollIntoView = vi.fn();
  push.mockReset();
  savePack.mockReset();
  savePack.mockResolvedValue(undefined);
  localStorage.clear();
  mobile.value = true;
  phone.value = false;
});

afterEach(() => {
  vi.useRealTimers();
});

async function answer(i: number, live: LiveStatus) {
  await act(async () => pending[i].resolve(live));
}

function pickDate(name: string, year?: string) {
  fireEvent.click(screen.getByRole('button', { name: /journey start date/i }));
  if (year) fireEvent.change(screen.getByLabelText('Year'), { target: { value: year } });
  fireEvent.click(screen.getByRole('button', { name }));
}

const punctuality = {
  summary: { average_arrival_delay_minutes: 15, average_departure_delay_minutes: 10, punctuality_percent: 40, max_delay_station: null },
  stations: [{ sequence: 4, code: 'TCCC', name: 'Test Station TCCC', day: 1, scheduled_arrival: '12:10', scheduled_departure: null, average_arrival_delay_minutes: 15, average_departure_delay_minutes: null }],
  basis: 'Test basis',
};

const row = (code: string) => screen.getByText(`Test Station ${code}`, { selector: '.rv-journey-stop span span' }).closest('li')!;

describe('JourneyTracker', () => {
  it('loads today first and shows a labelled timetable projection', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    expect(get).toHaveBeenCalledWith('/trains/90001/live', expect.objectContaining({ params: { date: '2026-11-02' } }));
    expect(screen.getByTestId('status-loading')).toBeInTheDocument();
    // The timetable is visible before the status arrives, with no progress states.
    expect(row('TBBB')).toHaveAttribute('data-display', 'scheduled');

    await answer(0, liveStatus());
    expect(screen.getByText('Current journey')).toBeInTheDocument();
    expect(screen.getByRole('progressbar', { name: 'Timetable progress' })).toHaveAttribute('aria-valuenow', '23');
    expect(row('TAAA')).toHaveAttribute('data-display', 'due-current');
    expect(screen.getByText(/position between/i)).toHaveTextContent('not a GPS position');
  });

  it('switches dates, never mixing data from the previous date', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, reportedStatus('2026-11-02'));
    expect(row('TAAA')).toHaveAttribute('data-display', 'passed');

    pickDate('Monday, 16 November 2026');
    expect(get).toHaveBeenLastCalledWith('/trains/90001/live', expect.objectContaining({ params: { date: '2026-11-16' } }));
    // While loading: the old journey's states, train marker and progress are gone.
    expect(screen.getByTestId('status-loading')).toBeInTheDocument();
    expect(row('TAAA')).toHaveAttribute('data-display', 'scheduled');
    expect(screen.getByTestId('map')).toHaveAttribute('data-train', '0');

    await answer(1, futureStatus('2026-11-16'));
    expect(screen.getByText('Scheduled journey')).toBeInTheDocument();
    expect(screen.queryByRole('progressbar')).not.toBeInTheDocument();
    expect(screen.getByText(/has not run yet/i)).toBeInTheDocument();
    expect(screen.getByTestId('map')).toHaveAttribute('data-train', '0');
    expect(screen.getByText(/may not run on 16 Nov 2026/)).toBeInTheDocument();
  });

  it('selects past dates and labels a historical timetable', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    pickDate('Saturday, 2 November 2024', '2024');
    expect(pending[0].signal.aborted).toBe(true); // the request for today was cancelled
    const past = futureStatus('2024-11-02');
    await answer(1, { ...past, phase: 'past', phase_label: 'Historical journey' });
    expect(screen.getByText('Historical timetable')).toBeInTheDocument();
    expect(screen.getByText(/no station is shown as passed/i)).toBeInTheDocument();
  });

  it('drops a late response for an earlier selection', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    pickDate('Monday, 16 November 2026');
    await answer(1, futureStatus('2026-11-16'));
    await answer(0, reportedStatus('2026-11-02')); // arrives late: must be ignored
    expect(screen.getByText('Scheduled journey')).toBeInTheDocument();
    expect(row('TAAA')).toHaveAttribute('data-display', 'scheduled');
  });

  it('does not refetch when the same date is picked again', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    pickDate('Monday, 2 November 2026 (today)');
    expect(liveCalls()).toBe(1);
  });

  it('shows an error with a retry, keeping the timetable', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await act(async () => pending[0].reject(new ApiError('down', 0, 'unreachable')));
    expect(screen.getByText(/API is unreachable/)).toBeInTheDocument();
    expect(row('TCCC')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(liveCalls()).toBe(2);
    await answer(1, liveStatus());
    expect(screen.getByText('Current journey')).toBeInTheDocument();
  });

  it('shows confirmed stations green with provider times, and the last reported station card', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, reportedStatus('2026-11-02'));
    expect(row('TAAA')).toHaveAttribute('data-display', 'passed');
    expect(within(row('TAAA')).getByTitle('Departed (reported), 5m late')).toHaveTextContent('10:05');
    expect(row('TBBB')).toHaveAttribute('data-display', 'current');
    expect(within(row('TBBB')).getByText('Last reported station')).toBeInTheDocument();
    expect(within(row('TBBB')).getByText(/Estimated position between/)).toBeInTheDocument();
    expect(row('TCCC')).toHaveAttribute('data-display', 'upcoming');
    expect(screen.getByRole('progressbar', { name: /route progress/i })).toHaveAttribute('aria-valuenow', '50');
    expect(screen.getByTestId('map')).toHaveAttribute('data-train', '1');
  });

  it('synchronises the selected station between timeline and map', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());

    // Timeline → map: highlight and fly there.
    fireEvent.click(within(row('TBBB')).getByRole('button', { name: /show on map/i }));
    expect(screen.getByTestId('map')).toHaveAttribute('data-selected', '2');
    expect(screen.getByTestId('map')).toHaveAttribute('data-fly', 'true');
    expect(row('TBBB')).toHaveAttribute('data-selected', 'true');

    // Map → timeline: highlight, scroll into view, no fly.
    fireEvent.click(screen.getByRole('button', { name: 'map TCCC' }));
    await waitFor(() => expect(row('TCCC')).toHaveAttribute('data-selected', 'true'));
    expect(row('TBBB')).toHaveAttribute('data-selected', 'false');
    expect(screen.getByTestId('map')).toHaveAttribute('data-fly', 'false');
    expect(Element.prototype.scrollIntoView).toHaveBeenCalled();

    // A pass-through point picked on the map expands the halts-only list.
    fireEvent.click(screen.getByRole('button', { name: 'map TPAS' }));
    expect(row('TPAS')).toHaveAttribute('data-selected', 'true');
  });

  it('uses current provider data: running days in the calendar, platforms, track and disruptions', async () => {
    provider = {
      '/schedule': {
        train: { number: '90001', name: 'Test Express', type: null, category: null, source: null, destination: null, run_days: ['mon', 'wed'], distance_km: null, duration_minutes: null, average_speed_kmh: null, max_speed_kmh: null, total_halts: null, return_train: null, classes: ['SL', '3A'], coach_position: null },
        route: [{ sequence: 2, station: { code: 'TBBB', name: 'Test Station TBBB' }, arrival: '11:00', departure: '11:10', arrival_day: 1, departure_day: 1, distance_km: 40, is_halt: true, platform: '4' }],
      },
      '/track': { coordinates: [[75, 20], [75.5, 20.5], [76, 21], [77, 22]] },
      '/disruptions': [
        { number: '90001', name: 'Test Express', type: null, journey_date: '2026-11-02', source: null, destination: null, primary_type: 'CANCELLED', running_status: 'cancelled', message: 'Train is cancelled', exceptions: [], rescheduled: null, partially_cancelled: null, diverted: null, updated_at: '2026-11-02T08:00:00+05:30' },
      ],
    };
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());

    await waitFor(() => expect(screen.getByTestId('map')).toHaveAttribute('data-track', '4'));
    expect(screen.getByText(/route along the railway track/i)).toBeInTheDocument();
    expect(screen.getByText('Cancelled on 02 Nov 2026')).toBeInTheDocument();
    expect(within(row('TBBB')).getByText(/PF 4/)).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /journey start date/i }));
    expect(screen.getByRole('button', { name: 'Monday, 2 November 2026 (today), runs on this day' })).toHaveAttribute('data-hint', 'runs');
    expect(screen.getByRole('button', { name: 'Tuesday, 3 November 2026, not scheduled on this day' })).toHaveAttribute('data-hint', 'not-running');
  });

  it('keeps the approximate line and no hints when the provider is unavailable', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    expect(screen.getByTestId('map')).toHaveAttribute('data-track', '0');
    expect(screen.getByText(/not surveyed track geometry/i)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /journey start date/i }));
    expect(screen.getByRole('button', { name: 'Monday, 2 November 2026 (today)' })).not.toHaveAttribute('data-hint');
  });

  it('keeps Seats & fare outside the section the sticky map column lives in', async () => {
    const { container } = render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    const layout = container.querySelector('.rv-journey-layout')!;
    const side = container.querySelector('.rv-journey-side')!;
    const seats = screen.getByRole('region', { name: 'Seat availability and fare' });
    expect(layout.contains(side)).toBe(true);
    expect(layout.contains(seats)).toBe(false);
    // The map column holds only the map and data-source cards; the main column holds the timeline and details.
    const main = container.querySelector('.rv-journey-main')!;
    expect(within(main as HTMLElement).getByRole('region', { name: 'Station timeline' })).toBeInTheDocument();
    expect(within(main as HTMLElement).getByRole('region', { name: 'Punctuality' })).toBeInTheDocument();
    expect(within(main as HTMLElement).getByRole('region', { name: 'Coach position' })).toBeInTheDocument();
  });

  it('shows nearby trains grouped, on the map and in the list, with honest sources', async () => {
    nearby['2026-11-02'] = nearbyResponse('2026-11-02', NEARBY_MIX);
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());

    const card = await screen.findByRole('region', { name: 'Nearby trains on this route' });
    await waitFor(() => expect(within(card).getByText('Ahead of this train')).toBeInTheDocument());
    // Groups start collapsed, with counts; open each one.
    const head = (name: RegExp) => within(card).getByRole('button', { name });
    expect(head(/^ahead of this train, 1 train$/i)).toHaveAttribute('aria-expanded', 'false');
    expect(within(card).queryByText('Test Train 90002')).not.toBeInTheDocument();
    for (const name of [/^ahead of this train/i, /^behind this train/i, /^opposite direction, 1 train$/i]) fireEvent.click(head(name));
    expect(head(/^ahead of this train, 1 train$/i)).toHaveAttribute('aria-expanded', 'true');
    expect(nearbyCalls()[0][1]).toEqual(expect.objectContaining({ params: { date: '2026-11-02', limit: 30 } }));
    expect(screen.getByTestId('map')).toHaveAttribute('data-nearby', '90002,90003,90004,90005');

    const item = (n: string) => within(card).getByText(`Test Train ${n}`).closest('li')!;
    expect(within(item('90002')).getByText('About 25 km ahead along the route')).toBeInTheDocument();
    expect(within(item('90003')).getByText('Timetable projection, not live')).toBeInTheDocument();
    expect(within(item('90003')).getByText(/no verified distance/)).toBeInTheDocument();
    expect(within(item('90003')).queryByText(/km behind along the route/)).not.toBeInTheDocument();
    expect(within(item('90004')).getByText('Opposite direction · approaching')).toBeInTheDocument();
    expect(within(card).getByText('Test Train 90002').closest('a')).toHaveAttribute('href', '/trains/90002');

    // Position unavailable is collapsed, and says why.
    fireEvent.click(head(/^position unavailable, 1 train$/i));
    expect(within(item('90005')).getByText(/No provider observation/)).toBeInTheDocument();
  });

  it('filters the map and list together', async () => {
    nearby['2026-11-02'] = nearbyResponse('2026-11-02', NEARBY_MIX);
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    await screen.findByText('Ahead of this train');

    fireEvent.click(screen.getByRole('button', { name: 'Opposite direction' }));
    expect(screen.getByTestId('map')).toHaveAttribute('data-nearby', '90004');
    fireEvent.click(screen.getByRole('button', { name: 'All trains' }));
    fireEvent.change(screen.getByLabelText('Position source'), { target: { value: 'scheduled' } });
    expect(screen.getByTestId('map')).toHaveAttribute('data-nearby', '90003');
  });

  it('asks for nearby trains only for a journey in progress, and refreshes on demand', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    await waitFor(() => expect(nearbyCalls()).toHaveLength(1));
    fireEvent.click(screen.getByRole('button', { name: 'Refresh nearby trains' }));
    await waitFor(() => expect(nearbyCalls()).toHaveLength(2));
    await screen.findByText(/No other train in the timetable shares/);

    pickDate('Monday, 16 November 2026');
    await answer(1, futureStatus('2026-11-16'));
    expect(screen.getByText(/Shown for a journey in progress/)).toBeInTheDocument();
    expect(nearbyCalls()).toHaveLength(2);
    expect(screen.getByTestId('map')).toHaveAttribute('data-nearby', '');
  });

  it('drops a nearby answer that belongs to another date', async () => {
    nearby['2026-11-02'] = { ...nearbyResponse('2026-11-02', NEARBY_MIX), selected_train: { ...nearbyResponse('2026-11-01', []).selected_train } };
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    await waitFor(() => expect(nearbyCalls()).toHaveLength(1));
    expect(screen.getByTestId('map')).toHaveAttribute('data-nearby', '');
  });

  it('shows actual times in red when the provider reported the train late there', async () => {
    const status = reportedStatus('2026-11-02');
    status.stops[1] = { ...status.stops[1], actual_arrival: '2026-11-02T11:08:00+05:30', arrival_delay_minutes: 8, actual_departure: '2026-11-02T11:10:00+05:30', departure_delay_minutes: 0 };
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, status);

    const late = within(row('TAAA')).getByTitle(/Departed/);
    expect(late).toHaveAttribute('data-late', 'true'); // 5 min late
    expect(within(row('TBBB')).getByTitle(/Arrived/)).toHaveAttribute('data-late', 'true');
    expect(within(row('TBBB')).getByTitle(/Departed/)).not.toHaveAttribute('data-late'); // on time
  });

  it('asks a passenger of a running journey once whether they are on board; No closes it', async () => {
    render(<JourneyTracker trainNumber="90001" trainName="Test Express" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    const dialog = screen.getByRole('dialog', { name: 'Inside this train?' });
    fireEvent.click(within(dialog).getByRole('radio', { name: 'No' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(savePack).not.toHaveBeenCalled();
    expect(localStorage.getItem('rv-onboard-choice:90001:2026-11-02')).toBe('no');
    // Still available on request.
    fireEvent.click(screen.getByRole('button', { name: 'On this train?' }));
    expect(screen.getByRole('dialog', { name: 'Inside this train?' })).toBeInTheDocument();
  });

  it('never asks on a desktop computer', async () => {
    mobile.value = false;
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'On this train?' })).not.toBeInTheDocument();
  });

  it('does not ask by itself for a journey that has not started', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, futureStatus('2026-11-02'));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'On this train?' })).toBeInTheDocument();
  });

  it('with GPS chosen, saves the journey (with usual delays) and opens On-board tracking', async () => {
    provider = { '/punctuality': punctuality };
    render(<JourneyTracker trainNumber="90001" trainName="Test Express" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    fireEvent.click(screen.getByRole('button', { name: 'On this train?' }));
    const dialog = screen.getByRole('dialog', { name: 'Inside this train?' });
    fireEvent.click(within(dialog).getByRole('radio', { name: 'Yes' }));
    fireEvent.click(within(dialog).getByRole('button', { name: /GPS/ }));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/onboard?start=gps#90001%3A2026-11-02'));
    expect(savePack).toHaveBeenCalledWith(expect.objectContaining({ id: '90001:2026-11-02', usual: { TCCC: 15 } }));
  });

  it('with the mobile network chosen, stays on the page and says how the journey is followed', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    fireEvent.click(screen.getByRole('button', { name: 'On this train?' }));
    const dialog = screen.getByRole('dialog', { name: 'Inside this train?' });
    fireEvent.click(within(dialog).getByRole('radio', { name: 'Yes' }));
    fireEvent.click(within(dialog).getByRole('button', { name: /Mobile network/ }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(screen.getByText(/following the live status over mobile data/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Switch to GPS/ })).toHaveAttribute('href', '/onboard?start=gps#90001%3A2026-11-02');
    expect(push).not.toHaveBeenCalled();
  });

  it('shifts upcoming halts by the reported delay', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, reportedStatus('2026-11-02'));
    expect(within(row('TCCC')).getByTitle('Expected arrival if the reported 10m late holds')).toHaveTextContent('12:20');
    // Stations already reported, and pass-through points, get no expected time.
    expect(within(row('TBBB')).queryByTitle(/Expected/)).not.toBeInTheDocument();
    expect(within(row('TPAS')).queryByTitle(/Expected/)).not.toBeInTheDocument();
    expect(screen.getByText(/Arrival at Test Station TCCC/).parentElement).toHaveTextContent('expected 12:20');
  });

  it('while standing at the reported station, expects its departure with the reported delay', async () => {
    const status = { ...reportedStatus('2026-11-02'), running_status: 'at_station' as const };
    status.stops[1] = { ...status.stops[1], actual_arrival: '2026-11-02T11:08:00+05:30', arrival_delay_minutes: 8 };
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, status);
    expect(within(row('TBBB')).getByTitle(/Arrived/)).toHaveTextContent('11:08');
    expect(within(row('TBBB')).getByTitle('Expected departure if the reported 10m late holds')).toHaveTextContent('11:20');
  });

  it('without a reported delay, shows when the train usually arrives', async () => {
    provider = { '/punctuality': punctuality };
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    await waitFor(() => expect(within(row('TCCC')).getByTitle(/Usual arrival/)).toHaveTextContent('~12:25'));
    expect(within(row('TBBB')).queryByTitle(/Usual arrival/)).not.toBeInTheDocument(); // no average for it
    expect(screen.getByText(/Arrival at Test Station TCCC/).parentElement).toHaveTextContent('usually 12:25');
  });

  it('never shows expected times for a past journey', async () => {
    provider = { '/punctuality': punctuality };
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, { ...reportedStatus('2026-11-02'), phase: 'past' });
    await waitFor(() => expect(screen.getByRole('region', { name: 'Punctuality' })).toHaveTextContent('Average arrival delay'));
    expect(screen.queryByTitle(/Expected|Usual/)).not.toBeInTheDocument();
    expect(screen.queryByText(/Arrival at/)).not.toBeInTheDocument();
  });
});

describe('JourneyTracker on a phone-width screen', () => {
  beforeEach(() => {
    phone.value = true;
  });

  const halt = (code: string) => screen.getByText(`Test Station ${code}`, { selector: '.rv-halts-row span span' }).closest('li')!;

  it('lists halts like On-board, with the stations passed without stopping collapsed under each halt', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, reportedStatus('2026-11-02'));
    expect(halt('TAAA')).toHaveAttribute('data-display', 'passed');
    expect(halt('TBBB')).toHaveAttribute('data-display', 'current');
    expect(screen.queryByText('Test Station TPAS', { selector: '.rv-halts-row span span' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /pass-through points/ })).not.toBeInTheDocument();

    const group = screen.getByRole('button', { name: '1 station without stop' });
    expect(group).toHaveAttribute('aria-expanded', 'false');
    fireEvent.click(group);
    expect(group).toHaveAttribute('aria-expanded', 'true');
    expect(halt('TPAS')).toHaveAttribute('data-pass', 'true');
    expect(halt('TPAS')).toHaveTextContent('passes, no stop');

    // The last reported station keeps its card; the halt row selects the station on the map.
    expect(within(halt('TBBB')).getByText('Last reported station')).toBeInTheDocument();
    fireEvent.click(within(halt('TCCC')).getByRole('button', { name: /Test Station TCCC/ }));
    expect(screen.getByTestId('map')).toHaveAttribute('data-selected', '4');
  });

  it('opens the group holding a pass-through point selected on the map', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    fireEvent.click(screen.getByRole('button', { name: 'map TPAS' }));
    expect(screen.getByRole('button', { name: '1 station without stop' })).toHaveAttribute('aria-expanded', 'true');
    expect(halt('TPAS')).toHaveAttribute('data-selected', 'true');
  });

  it('collapses cards from their title; secondary cards start collapsed', async () => {
    render(<JourneyTracker trainNumber="90001" stops={TEST_STOPS} />);
    await answer(0, liveStatus());
    const stations = screen.getByRole('region', { name: 'Station timeline' });
    expect(stations).toHaveAttribute('data-collapsed', 'false');
    expect(screen.getByRole('region', { name: 'Nearby trains on this route' })).toHaveAttribute('data-collapsed', 'true');

    const title = within(stations).getByRole('button', { name: 'Stations' });
    expect(title).toHaveAttribute('aria-expanded', 'true');
    fireEvent.click(title);
    expect(title).toHaveAttribute('aria-expanded', 'false');
    expect(stations).toHaveAttribute('data-collapsed', 'true');
  });
});
