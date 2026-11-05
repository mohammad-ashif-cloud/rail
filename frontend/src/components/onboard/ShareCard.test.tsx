import { describe, expect, it, vi, beforeEach } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { JourneyPack } from '@/lib/onboard/pack';
import type { TrackingReading } from './useOnboardTracking';
import { LocationBadge } from '@/components/ui/Badges';

const post = vi.fn();
vi.mock('@/lib/api/client', () => ({ api: { post: (...args: unknown[]) => post(...args) } }));
vi.mock('@/lib/onboard/store', () => ({ savePack: vi.fn(() => Promise.resolve()) }));
const scanCells = vi.fn();
vi.mock('@/lib/native/cells', () => ({ scanCells: () => scanCells() }));

const { ShareCard } = await import('./ShareCard');

const pack = (share: JourneyPack['share']): JourneyPack => ({
  id: '90001:2026-11-05',
  version: 1,
  trainNumber: '90001',
  trainName: 'Test Express',
  journeyDate: '2026-11-05',
  savedAt: '2026-11-05T04:00:00Z',
  timetableLabel: null,
  stops: [],
  line: { coordinates: [], source: 'stations' },
  status: null,
  share,
});

const reading = (timestamp: number, onRoute = true): TrackingReading => ({
  fix: { lat: 20.5, lng: 75.5, accuracy: 15, speed: 20, timestamp },
  located: { alongKm: 50, offRouteKm: 0.1, onRoute, previousHalt: null, nextHalt: null, atHalt: null, kmToNext: null },
  speedKmh: 72,
});

const enabled = { enabled: true, token: 'test-token-1234567890' };

describe('ShareCard', () => {
  beforeEach(() => {
    post.mockReset();
    scanCells.mockReset().mockResolvedValue([]);
  });

  it('is off by default and sends nothing', () => {
    render(<ShareCard pack={pack(null)} reading={reading(1_000)} trackingOn online onUpdate={vi.fn()} />);
    expect(screen.getByRole('switch')).not.toBeChecked();
    expect(post).not.toHaveBeenCalled();
  });

  it('turning it on stores consent with a fresh random token', () => {
    const onUpdate = vi.fn();
    render(<ShareCard pack={pack(null)} reading={null} trackingOn online onUpdate={onUpdate} />);
    fireEvent.click(screen.getByRole('switch'));
    const next = onUpdate.mock.calls[0][0] as JourneyPack;
    expect(next.share?.enabled).toBe(true);
    expect(next.share?.token).toMatch(/^[0-9a-f-]{36}$/);
  });

  it('sends on-route fixes at most every 30 seconds and shows the outcome', async () => {
    post.mockResolvedValue({ data: { data: { accepted: true, reason: null } } });
    const { rerender } = render(<ShareCard pack={pack(enabled)} reading={reading(100_000)} trackingOn online onUpdate={vi.fn()} />);
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Shared'));
    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0][0]).toBe('/trains/90001/crowd-samples');
    expect(post.mock.calls[0][1]).toMatchObject({ date: '2026-11-05', token: enabled.token, latitude: 20.5, recorded_at: 100_000, simulated: false });
    // The website sees no cells and sends no `cells` key.
    expect(post.mock.calls[0][1]).not.toHaveProperty('cells');

    rerender(<ShareCard pack={pack(enabled)} reading={reading(110_000)} trackingOn online onUpdate={vi.fn()} />);
    rerender(<ShareCard pack={pack(enabled)} reading={reading(131_000)} trackingOn online onUpdate={vi.fn()} />);
    await waitFor(() => expect(post).toHaveBeenCalledTimes(2));
  });

  it('adds the mobile cells the phone sees, without the connected flag', async () => {
    scanCells.mockResolvedValue([{ radio: 'lte', mcc: 999, mnc: 99, area: 9001, cid: 9123456, registered: true }]);
    post.mockResolvedValue({ data: { data: { accepted: true, reason: null } } });
    render(<ShareCard pack={pack(enabled)} reading={reading(1_000)} trackingOn online onUpdate={vi.fn()} />);
    await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
    expect(post.mock.calls[0][1].cells).toEqual([{ radio: 'lte', mcc: 999, mnc: 99, area: 9001, cid: 9123456 }]);
  });

  it('does not send off the route, offline or without tracking', () => {
    render(<ShareCard pack={pack(enabled)} reading={reading(1_000, false)} trackingOn online onUpdate={vi.fn()} />);
    render(<ShareCard pack={pack(enabled)} reading={reading(1_000)} trackingOn online={false} onUpdate={vi.fn()} />);
    render(<ShareCard pack={pack(enabled)} reading={reading(1_000)} trackingOn={false} online onUpdate={vi.fn()} />);
    expect(post).not.toHaveBeenCalled();
    expect(screen.getByText(/Offline: nothing is sent/)).toBeInTheDocument();
  });

  it('explains why the server did not use a position', async () => {
    post.mockResolvedValue({ data: { data: { accepted: false, reason: 'off_route' } } });
    render(<ShareCard pack={pack(enabled)} reading={reading(1_000)} trackingOn online onUpdate={vi.fn()} />);
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent("you don't seem to be on this train's route"));
  });
});

describe('LocationBadge for passengers', () => {
  it('says the position comes from passengers, with the number of phones', () => {
    render(<LocationBadge type="reported" passengers={3} />);
    expect(screen.getByText(/Passengers' GPS · 3/)).toHaveAttribute('title', expect.stringContaining('not an official report'));
  });
});
