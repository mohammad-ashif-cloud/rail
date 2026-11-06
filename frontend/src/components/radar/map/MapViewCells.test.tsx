import { act, render, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { FakeMap } from '@/test/fakeMap';
import { cellsResponse } from '@/test/cellFixtures';
import { useRadarStore } from '@/store/radarStore';
import { CELL_LAYERS } from '@/components/cells/cellLayers';

vi.mock('maplibre-gl', async () => (await import('@/test/fakeMap')).maplibreMock());
vi.mock('maplibre-gl/dist/maplibre-gl.css', () => ({}));
const get = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api/client', () => ({ api: { get } }));

import MapView from './MapView';

const TRAIN_LAYERS = ['rv-train-clusters', 'rv-train-cluster-count', 'rv-trains', 'rv-train-labels', 'rv-train-pulse', 'rv-train-selected', 'rv-train-selected-label'];

async function mountMap() {
  render(<MapView india={null} network={null} trains={[]} route={null} onFatal={vi.fn()} onBasemapError={vi.fn()} />);
  await waitFor(() => expect(FakeMap.created.length).toBeGreaterThan(0));
  const map = FakeMap.created[FakeMap.created.length - 1];
  await act(async () => map.emit('style.load'));
  return map;
}

beforeEach(() => {
  FakeMap.created = [];
  get.mockReset().mockResolvedValue({ data: cellsResponse([]) });
  useRadarStore.setState({ layers: { corridors: true, network: true, stations: true, trains: true, cells: false } });
});

describe('Live Radar cell layer', () => {
  it('is off by default and makes no cell requests', async () => {
    const map = await mountMap();

    for (const id of CELL_LAYERS) expect(map.getLayoutProperty(id, 'visibility')).toBe('none');
    expect(get).not.toHaveBeenCalled();
  });

  it('turns on under the railway overlays without touching train or route layers', async () => {
    const map = await mountMap();
    const trainSpecs = TRAIN_LAYERS.map((id) => JSON.stringify(map.layerSpecs[id]));
    const routeSpecs = ['rv-route-glow', 'rv-route', 'rv-route-halts'].map((id) => JSON.stringify(map.layerSpecs[id]));

    await act(async () => useRadarStore.getState().toggleLayer('cells'));

    for (const id of CELL_LAYERS) expect(map.getLayoutProperty(id, 'visibility')).toBe('visible');
    await waitFor(() => expect(get).toHaveBeenCalledWith('/cell-locations', expect.anything()));
    // Drawn below the route and the trains.
    const order = map.layerOrder;
    expect(order.indexOf('rv-cells')).toBeLessThan(order.indexOf('rv-route-glow'));
    expect(order.indexOf('rv-cell-selected')).toBeLessThan(order.indexOf('rv-trains'));
    // Train and route styling unchanged, and still visible.
    expect(TRAIN_LAYERS.map((id) => JSON.stringify(map.layerSpecs[id]))).toEqual(trainSpecs);
    expect(['rv-route-glow', 'rv-route', 'rv-route-halts'].map((id) => JSON.stringify(map.layerSpecs[id]))).toEqual(routeSpecs);
    for (const id of TRAIN_LAYERS) expect(map.getLayoutProperty(id, 'visibility')).toBe('visible');

    await act(async () => useRadarStore.getState().toggleLayer('cells'));
    for (const id of CELL_LAYERS) expect(map.getLayoutProperty(id, 'visibility')).toBe('none');
    for (const id of TRAIN_LAYERS) expect(map.getLayoutProperty(id, 'visibility')).toBe('visible');
  });

  it('keeps the train layer toggle independent of the cell layer', async () => {
    const map = await mountMap();
    await act(async () => useRadarStore.getState().toggleLayer('cells'));

    await act(async () => useRadarStore.getState().toggleLayer('trains'));

    for (const id of TRAIN_LAYERS) expect(map.getLayoutProperty(id, 'visibility')).toBe('none');
    for (const id of CELL_LAYERS) expect(map.getLayoutProperty(id, 'visibility')).toBe('visible');
  });
});
