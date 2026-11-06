import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/errors';
import type { CellStatistics } from '@/lib/api/types';
import { FakeMap } from '@/test/fakeMap';
import { cellFixture, cellsResponse } from '@/test/cellFixtures';

vi.mock('maplibre-gl', async () => (await import('@/test/fakeMap')).maplibreMock());
vi.mock('maplibre-gl/dist/maplibre-gl.css', () => ({}));
const get = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api/client', () => ({ api: { get } }));

import { CellExplorer } from './CellExplorer';

const STATS: CellStatistics = {
  region: { code: 'delhi-ncr', name: 'Delhi/NCR (pilot area)', places: [], boundary_note: 'Pilot extraction area, not an official administrative boundary.' },
  total_cells: 12345,
  by_radio: [
    { radio_type: 'LTE', count: 10000 },
    { radio_type: 'GSM', count: 2345 },
  ],
  by_quality: { high: 5000 },
  by_acquisition: { export: 12000, area_api: 345 },
  newest_retrieval: '2026-11-06T12:30:00Z',
  freshness: { oldest_source_update: '2025-06-01T00:00:00Z', newest_source_update: '2026-11-04T00:00:00Z', updated_within: {}, note: 'Freshness note.' },
  last_import: { id: 3, mode: 'full', status: 'completed', snapshot_date: '2026-11-05', completed_at: null, inserted_rows: 1, updated_rows: 0, rejected_rows: 0, valid_row_percent: 100 },
  last_full_import: null,
};

type Route = (params: Record<string, unknown>) => unknown;
function routeApi(routes: Record<string, Route>) {
  get.mockImplementation((url: string, config: { params?: Record<string, unknown> } = {}) => {
    const handler = routes[url];
    if (!handler) return Promise.resolve({ data: { data: [] } });
    try {
      const result = handler(config.params ?? {});
      return result instanceof Error ? Promise.reject(result) : Promise.resolve({ data: result });
    } catch (e) {
      return Promise.reject(e);
    }
  });
}

beforeEach(() => {
  FakeMap.created = [];
  get.mockReset();
});

// The first test pays for loading the page and map modules cold.
describe('Cell towers explorer', { timeout: 15_000 }, () => {
  it('shows loading, then the dataset figures, attribution and limitations', async () => {
    routeApi({
      '/cell-locations/statistics': () => ({ data: STATS }),
      '/cell-locations/operators': () => ({ data: [{ mcc: 404, mnc: 99, operator: null, count: 12345 }] }),
      '/cell-locations': () => cellsResponse([]),
    });
    render(<CellExplorer />);

    expect(screen.getByText('Loading dataset figures…')).toBeInTheDocument();
    const dataset = (await screen.findByText('Stored cell locations')).closest('section')!;
    expect(within(dataset).getByText('12,345')).toBeInTheDocument();
    expect(within(dataset).getByText('LTE (4G)')).toBeInTheDocument();
    expect(within(dataset).getByText('2026-11-05')).toBeInTheDocument();
    expect(within(dataset).getByText(/not an official administrative boundary/)).toBeInTheDocument();
    // Operators are offered by MCC/MNC; no names are invented.
    expect(await screen.findByRole('option', { name: 'MCC 404 · MNC 99 (12,345)' })).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'OpenCellID' })[0]).toHaveAttribute('href', 'https://opencellid.org');
    expect(screen.getAllByRole('link', { name: 'CC BY-SA 4.0' })[0]).toHaveAttribute('href', 'https://creativecommons.org/licenses/by-sa/4.0/');
    expect(screen.getByText(/do not show which cell a train or phone is connected to/)).toBeInTheDocument();
  });

  it('says so when the server has the feature switched off', async () => {
    routeApi({ '/cell-locations/statistics': () => new ApiError('Cell location data is not available on this server.', 503, 'cell_data_disabled') });
    render(<CellExplorer />);

    expect(await screen.findByText('Cell location data is not available')).toBeInTheDocument();
  });

  it('shows an error when the dataset figures fail to load', async () => {
    routeApi({ '/cell-locations/statistics': () => new ApiError('Request failed (500)', 500) });
    render(<CellExplorer />);

    expect(await screen.findByText('Request failed (500)')).toBeInTheDocument();
  });

  it('searches by Cell ID, handles no results, and selects a hit', async () => {
    let calls = 0;
    routeApi({
      '/cell-locations/statistics': () => ({ data: STATS }),
      '/cell-locations': (p) => {
        if (!p.cell_id) return cellsResponse([]);
        calls++;
        return cellsResponse(calls === 1 ? [] : [cellFixture({ id: 9, cell_id: 912345, radio_type: 'NR', area_code_type: 'TAC' })]);
      },
    });
    render(<CellExplorer />);
    const input = screen.getByLabelText('Cell ID');

    fireEvent.change(input, { target: { value: 'abc' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search cell ID' }));
    expect(await screen.findByText('Enter a numeric Cell ID.')).toBeInTheDocument();

    fireEvent.change(input, { target: { value: '912345' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search cell ID' }));
    expect(await screen.findByText('No stored cell has that ID (with these filters).')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Search cell ID' }));
    const hit = await screen.findByRole('button', { name: /NR 912345/ });
    expect(get).toHaveBeenCalledWith('/cell-locations', expect.objectContaining({ params: expect.objectContaining({ cell_id: '912345' }) }));
    fireEvent.click(hit);
    expect(screen.getByLabelText('Cell 912345')).toHaveTextContent('NR (5G) cell');
  });

  it('looks up nearby cells with distances and shows API errors', async () => {
    const nearby = vi.fn<Route>()
      .mockReturnValueOnce(cellsResponse([cellFixture({ id: 2, cell_id: 900002, distance_km: 1.234 })]))
      .mockReturnValueOnce(new ApiError('The given data was invalid.', 422));
    routeApi({ '/cell-locations/statistics': () => ({ data: STATS }), '/cell-locations/nearby': nearby });
    render(<CellExplorer />);

    fireEvent.change(screen.getByLabelText('Latitude'), { target: { value: '28.61' } });
    fireEvent.change(screen.getByLabelText('Longitude'), { target: { value: '77.2' } });
    fireEvent.click(screen.getByRole('button', { name: 'Find' }));

    expect(await screen.findByRole('button', { name: /900002.*1\.23 km/ })).toBeInTheDocument();
    expect(nearby).toHaveBeenCalledWith(expect.objectContaining({ latitude: '28.61', longitude: '77.2', radius_km: '2' }));

    fireEvent.click(screen.getByRole('button', { name: 'Find' }));
    expect(await screen.findByText('The given data was invalid.')).toBeInTheDocument();
  });

  it('applies technology and quality filters to the map request', async () => {
    routeApi({ '/cell-locations/statistics': () => ({ data: STATS }), '/cell-locations': () => cellsResponse([]) });
    render(<CellExplorer />);
    await waitFor(() => expect(FakeMap.created.length).toBe(1));
    await act(async () => FakeMap.created[0].emit('style.load'));
    await waitFor(() => expect(get).toHaveBeenCalledWith('/cell-locations', expect.objectContaining({ params: expect.objectContaining({ bbox: expect.any(String) }) })));

    const lte = screen.getByRole('button', { name: 'LTE (4G)' });
    fireEvent.click(lte);
    fireEvent.click(screen.getByRole('button', { name: 'High' }));

    expect(lte).toHaveAttribute('aria-pressed', 'true');
    await waitFor(() =>
      expect(get).toHaveBeenLastCalledWith('/cell-locations', expect.objectContaining({ params: expect.objectContaining({ radio: 'LTE', quality: 'high' }) })),
    );
  });

  it('filters by source and region, and the dataset card counts each source', async () => {
    const regions = [
      { code: 'delhi-ncr', name: 'Delhi/NCR (pilot area)', places: [], boundary_note: '' },
      { code: 'test-two', name: 'Test Two', places: [], boundary_note: '' },
    ];
    routeApi({
      '/cell-locations/statistics': () => ({ data: STATS }),
      '/cell-locations/regions': () => ({ data: regions }),
      '/cell-locations': () => cellsResponse([]),
    });
    render(<CellExplorer />);
    await waitFor(() => expect(FakeMap.created.length).toBe(1));
    await act(async () => FakeMap.created[0].emit('style.load'));

    expect(await screen.findByText('Source: Area search')).toBeInTheDocument();
    expect(screen.getByText('345')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Area search' }));
    fireEvent.change(await screen.findByRole('combobox', { name: 'Region' }), { target: { value: 'test-two' } });

    await waitFor(() =>
      expect(get).toHaveBeenLastCalledWith('/cell-locations', expect.objectContaining({ params: expect.objectContaining({ acquisition: 'area_api', region: 'test-two' }) })),
    );
    expect(get).toHaveBeenCalledWith('/cell-locations/statistics', expect.objectContaining({ params: { region: 'test-two' } }));
  });
});
