import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Map as MapLibreMap } from 'maplibre-gl';
import { ApiError } from '@/lib/api/errors';
import { NO_CELL_FILTERS, type CellFilters } from '@/lib/cells/cells';
import { FakeMap } from '@/test/fakeMap';
import { cellFixture, cellsResponse } from '@/test/cellFixtures';
import { CellDetails } from './CellDetails';
import { CellLayerStatusLine } from './CellNotes';
import { CELL_LAYERS, CELL_SOURCE } from './cellLayers';
import { useCellLayer } from './useCellLayer';

const get = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api/client', () => ({ api: { get } }));

function Harness({ map, enabled = true, filters = NO_CELL_FILTERS, blocking = [] as string[] }: { map: FakeMap; enabled?: boolean; filters?: CellFilters; blocking?: string[] }) {
  const layer = useCellLayer(map as unknown as MapLibreMap, { enabled, filters, blockingLayers: blocking, beforeId: 'rv-trains' });
  return (
    <>
      <CellLayerStatusLine {...layer} onRetry={layer.reload} />
      {layer.selected && <CellDetails cell={layer.selected} onClose={() => layer.select(null)} />}
    </>
  );
}

function newMap() {
  const map = new FakeMap();
  // An existing overlay the cells must stay under.
  map.addLayer({ id: 'rv-trains' });
  return map;
}

const lastData = (map: FakeMap) => map.sources[CELL_SOURCE].setData.mock.lastCall?.[0] as GeoJSON.FeatureCollection;

beforeEach(() => {
  get.mockReset();
  vi.useRealTimers();
});

describe('cell map layer', () => {
  it('adds clustered cell layers below existing overlays, with the licence attribution', async () => {
    get.mockResolvedValue({ data: cellsResponse([]) });
    const map = newMap();
    render(<Harness map={map} />);

    expect(map.sources[CELL_SOURCE].options).toMatchObject({ cluster: true, clusterMaxZoom: 13 });
    expect(String(map.sources[CELL_SOURCE].options.attribution)).toContain('CC BY-SA 4.0');
    expect(map.layerOrder[map.layerOrder.length - 1]).toBe('rv-trains');
    for (const id of CELL_LAYERS) expect(map.getLayer(id)).toBeDefined();
    await screen.findByText(/No stored cell locations/);
  });

  it('renders markers at the stored coordinates and reports the count', async () => {
    get.mockResolvedValue({ data: cellsResponse([cellFixture({ id: 1 }), cellFixture({ id: 2, latitude: 28.65, longitude: 77.1, radio_type: 'NR' })]) });
    const map = newMap();
    render(<Harness map={map} />);

    await screen.findByText('2 cell locations in view');
    expect(get).toHaveBeenCalledWith('/cell-locations', expect.objectContaining({ params: { bbox: '77.0000,28.5000,77.3000,28.7000' } }));
    expect(lastData(map).features.map((f) => (f.geometry as GeoJSON.Point).coordinates)).toEqual([
      [77.209, 28.6139],
      [77.1, 28.65],
    ]);
  });

  it('shows a loading state, then says when results were capped', async () => {
    let resolve!: (v: unknown) => void;
    get.mockReturnValue(new Promise((r) => (resolve = r)));
    render(<Harness map={newMap()} />);

    expect(screen.getByRole('status')).toHaveTextContent('Loading cell locations…');
    await act(async () => resolve({ data: cellsResponse([cellFixture()], true) }));
    expect(screen.getByRole('status')).toHaveTextContent('1 cell location in view (best-supported shown; zoom in for all)');
  });

  it('asks the user to zoom in instead of loading a whole country', async () => {
    const map = newMap();
    map.zoom = 6;
    render(<Harness map={map} />);

    expect(await screen.findByText('Zoom in to a city to see cell locations.')).toBeInTheDocument();
    expect(get).not.toHaveBeenCalled();
  });

  it('shows an error with a retry, and a separate state when the feature is off on the server', async () => {
    get.mockRejectedValueOnce(new ApiError('Request failed (500)', 500)).mockResolvedValueOnce({ data: cellsResponse([cellFixture()]) });
    const map = newMap();
    const { unmount } = render(<Harness map={map} />);

    expect(await screen.findByRole('alert')).toHaveTextContent('Cell locations could not be loaded.');
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    await screen.findByText('1 cell location in view');
    unmount();

    get.mockRejectedValueOnce(new ApiError('Cell location data is not available on this server.', 503, 'cell_data_disabled'));
    render(<Harness map={newMap()} />);
    expect(await screen.findByText('Cell location data is not available on this server.')).toBeInTheDocument();
  });

  it('hides the layers and stops fetching when switched off', async () => {
    get.mockResolvedValue({ data: cellsResponse([]) });
    const map = newMap();
    const { rerender } = render(<Harness map={map} />);
    await screen.findByText(/No stored cell locations/);

    rerender(<Harness map={map} enabled={false} />);

    for (const id of CELL_LAYERS) expect(map.getLayoutProperty(id, 'visibility')).toBe('none');
    expect(map.getLayoutProperty('rv-trains', 'visibility')).toBeUndefined();
    expect(map.handlers.moveend ?? []).toHaveLength(0);
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });

  it('sends technology and operator filters to the API', async () => {
    get.mockResolvedValue({ data: cellsResponse([]) });
    render(<Harness map={newMap()} filters={{ radios: ['LTE', 'NR'], operator: '404-99', qualities: [] }} />);

    await waitFor(() =>
      expect(get).toHaveBeenCalledWith('/cell-locations', expect.objectContaining({ params: expect.objectContaining({ radio: 'LTE,NR', mcc: '404', mnc: '99' }) })),
    );
  });

  it('refetches the viewport after the map moves', async () => {
    get.mockResolvedValue({ data: cellsResponse([]) });
    const map = newMap();
    render(<Harness map={map} />);
    await screen.findByText(/No stored cell locations/);

    map.bounds = { west: 77.4, south: 28.4, east: 77.5, north: 28.5 };
    await act(async () => {
      map.emit('moveend');
      await new Promise((r) => setTimeout(r, 300));
    });

    expect(get).toHaveBeenLastCalledWith('/cell-locations', expect.objectContaining({ params: { bbox: '77.4000,28.4000,77.5000,28.5000' } }));
  });

  it('opens a popup with the cell details and draws the approximate range ring', async () => {
    const cell = cellFixture({ id: 5, cell_id: 912345, estimated_range_m: 1500, sample_count: 3, quality: 'low' });
    get.mockResolvedValue({ data: cellsResponse([cell]) });
    const map = newMap();
    render(<Harness map={map} />);
    await screen.findByText('1 cell location in view');

    map.rendered = { 'rv-cells': [{ layer: { id: 'rv-cells' }, properties: { id: 5 }, geometry: { type: 'Point', coordinates: [77.209, 28.6139] } }] };
    await act(async () => map.emit('click', { point: { x: 10, y: 10 } }));

    const details = screen.getByLabelText('Cell 912345');
    expect(details).toHaveTextContent('LTE (4G) cell');
    expect(details).toHaveTextContent('MCC 404 · MNC 99');
    expect(details).toHaveTextContent('TAC9001');
    expect(details).toHaveTextContent('PCI7');
    expect(details).toHaveTextContent('28.61390, 77.20900');
    expect(details).toHaveTextContent('about 1.5 km (approximate)');
    expect(details).toHaveTextContent('Supporting measurements3');
    expect(details).toHaveTextContent('30 Oct 2026');
    expect(details).toHaveTextContent('Low');
    expect(details).toHaveTextContent('not guaranteed coverage');
    expect(details.textContent).not.toMatch(/\bGPS\b|\blive\b/i);
    expect(map.filters['rv-cell-selected']).toEqual(['==', ['get', 'id'], 5]);
    const ring = map.sources['rv-cell-range'].setData.mock.lastCall?.[0] as GeoJSON.FeatureCollection;
    expect(ring.features).toHaveLength(1);

    fireEvent.click(screen.getByRole('button', { name: 'Close cell details' }));
    expect(screen.queryByLabelText('Cell 912345')).not.toBeInTheDocument();
    expect(map.filters['rv-cell-selected']).toEqual(['==', ['get', 'id'], -1]);
  });

  it('leaves clicks on train markers to the trains', async () => {
    get.mockResolvedValue({ data: cellsResponse([cellFixture({ id: 5 })]) });
    const map = newMap();
    render(<Harness map={map} blocking={['rv-trains']} />);
    await screen.findByText('1 cell location in view');

    map.rendered = {
      'rv-trains': [{ layer: { id: 'rv-trains' }, properties: {} }],
      'rv-cells': [{ layer: { id: 'rv-cells' }, properties: { id: 5 }, geometry: { type: 'Point', coordinates: [77.2, 28.6] } }],
    };
    await act(async () => map.emit('click', { point: { x: 1, y: 1 } }));

    expect(screen.queryByLabelText(/^Cell /)).not.toBeInTheDocument();
  });

  it('zooms into a cluster when it is clicked', async () => {
    get.mockResolvedValue({ data: cellsResponse([cellFixture()]) });
    const map = newMap();
    render(<Harness map={map} />);
    await screen.findByText('1 cell location in view');

    map.rendered = { 'rv-cell-clusters': [{ layer: { id: 'rv-cell-clusters' }, properties: { cluster_id: 3 }, geometry: { type: 'Point', coordinates: [77.2, 28.6] } }] };
    await act(async () => map.emit('click', { point: { x: 1, y: 1 } }));

    expect(map.sources[CELL_SOURCE].getClusterExpansionZoom).toHaveBeenCalledWith(3);
    await waitFor(() => expect(map.easeTo).toHaveBeenCalledWith({ center: [77.2, 28.6], zoom: 14.2 }));
  });
});
