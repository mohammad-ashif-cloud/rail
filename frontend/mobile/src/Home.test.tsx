import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const get = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api/client', () => ({ api: { get } }));

import { Home } from './Home';
import { addRecentStation, addRecentTrain } from './recent';

const nearbyStations = [
  { code: 'TNEA', name: 'Test Station Near', state: null, distance_km: 1.24 },
  { code: 'TFAR', name: 'Test Station Far', state: null, distance_km: 12.6 },
];

let position: { latitude: number; longitude: number } | 'denied' = { latitude: 21.123456, longitude: 76.987654 };
let permission: PermissionState = 'prompt';

beforeEach(() => {
  localStorage.clear();
  get.mockReset();
  get.mockImplementation((url: string) => {
    if (url === '/stations/nearby') return Promise.resolve({ data: { data: nearbyStations } });
    return Promise.resolve({ data: { data: [] } });
  });
  position = { latitude: 21.123456, longitude: 76.987654 };
  permission = 'prompt';
  Object.defineProperty(navigator, 'geolocation', {
    configurable: true,
    value: {
      getCurrentPosition: (ok: PositionCallback, fail: PositionErrorCallback) =>
        position === 'denied'
          ? fail({ code: 1, PERMISSION_DENIED: 1, message: 'denied' } as GeolocationPositionError)
          : ok({ coords: position } as GeolocationPosition),
    },
  });
  Object.defineProperty(navigator, 'permissions', {
    configurable: true,
    value: { query: () => Promise.resolve({ state: permission }) },
  });
});

afterEach(() => vi.restoreAllMocks());

describe('Home', () => {
  it('shows the last five trains searched, like the train list, and opens one', () => {
    for (let i = 1; i <= 6; i++) addRecentTrain(JSON.parse(localStorage.getItem('rv-app-recent-trains') ?? '[]'), { number: `9000${i}`, name: `Test Express ${i}`, from: 'TAAA', to: 'TBBB' });
    const open = vi.fn();
    render(<Home open={open} />);

    const history = screen.getByRole('region', { name: 'Search history' });
    const rows = within(history).getAllByRole('button', { name: /Test Express/ });
    expect(rows).toHaveLength(5);
    expect(rows[0]).toHaveTextContent('90006 Test Express 6');
    expect(rows[0]).toHaveTextContent('TAAA - TBBB');

    fireEvent.click(rows[2]);
    expect(open).toHaveBeenCalledWith('/trains/90004');
    // The opened train moves to the top.
    expect(within(history).getAllByRole('button', { name: /Test Express/ })[0]).toHaveTextContent('90004');
  });

  it('shows recent stations when a station field is tapped, and fills the field from one', () => {
    addRecentStation([], { code: 'TBBB', name: 'Test Station TBBB', state: null });
    render(<Home open={vi.fn()} />);

    const from = screen.getByRole('combobox', { name: 'From station' });
    fireEvent.focus(from);
    const list = screen.getByRole('listbox', { name: 'From station suggestions' });
    expect(within(list).getByText('Recent')).toBeInTheDocument();
    fireEvent.click(within(list).getByRole('button', { name: 'Test Station TBBB (TBBB)' }));
    expect(from).toHaveValue('Test Station TBBB (TBBB)');
  });

  it('asks for the position only on request, sends it rounded, and lists nearby stations with distances', async () => {
    const open = vi.fn();
    render(<Home open={open} />);
    const board = screen.getByRole('combobox', { name: 'Station departure board' });
    await act(async () => fireEvent.focus(board));
    expect(get).not.toHaveBeenCalledWith('/stations/nearby', expect.anything());

    await act(async () => fireEvent.click(screen.getByRole('button', { name: /Show stations near me/ })));
    expect(get).toHaveBeenCalledWith('/stations/nearby', { params: { latitude: 21.123, longitude: 76.988, limit: 5 } });
    const near = screen.getByRole('button', { name: /Test Station Near \(TNEA\)/ });
    expect(near).toHaveTextContent('1.2 km');

    // Picking a station on the departure board opens it and remembers it.
    fireEvent.click(near);
    expect(open).toHaveBeenCalledWith('/stations/TNEA');
    expect(JSON.parse(localStorage.getItem('rv-app-recent-stations')!)[0].code).toBe('TNEA');
    // Back on Home the field is ready for the next search.
    expect(board).toHaveValue('');
  });

  it('loads nearby stations by itself when location access was already granted', async () => {
    permission = 'granted';
    render(<Home open={vi.fn()} />);
    await act(async () => fireEvent.focus(screen.getByRole('combobox', { name: 'To station' })));
    expect(screen.getByRole('button', { name: /Test Station Far \(TFAR\)/ })).toHaveTextContent('13 km');
  });

  it('says how to allow location when it was refused', async () => {
    position = 'denied';
    render(<Home open={vi.fn()} />);
    await act(async () => fireEvent.focus(screen.getByRole('combobox', { name: 'From station' })));
    await act(async () => fireEvent.click(screen.getByRole('button', { name: /Show stations near me/ })));
    expect(screen.getByText(/Location access is off for RailVerse/)).toBeInTheDocument();
    expect(get).not.toHaveBeenCalledWith('/stations/nearby', expect.anything());
  });
});
