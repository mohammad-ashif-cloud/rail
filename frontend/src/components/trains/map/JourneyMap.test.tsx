import { StrictMode } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { timelineRows } from '@/lib/journey/timeline';
import { NEARBY_MIX, TEST_STOPS, liveStatus } from '@/test/journeyFixtures';

type Handler = (e: unknown) => void;

const { FakeMap, maps } = vi.hoisted(() => {
  const maps = { created: [] as InstanceType<typeof FakeMap>[], removed: 0 };
  class FakeMap {
    handlers: Record<string, Handler[]> = {};
    sources: Record<string, { setData: ReturnType<typeof vi.fn> }> = {};
    layers = new Set<string>();
    fitBounds = vi.fn();
    flyTo = vi.fn();
    setFilter = vi.fn();
    resize = vi.fn();
    touchZoomRotate = { disableRotation: vi.fn() };
    rendered: unknown[] = [];
    constructor(public options: { container: HTMLElement }) {
      maps.created.push(this);
    }
    on(event: string, handler: Handler) {
      (this.handlers[event] ??= []).push(handler);
      return this;
    }
    once(event: string, handler: Handler) {
      return this.on(event, handler);
    }
    emit(event: string, e: unknown = {}) {
      for (const h of this.handlers[event] ?? []) h(e);
    }
    addControl() {}
    addSource(id: string) {
      this.sources[id] = { setData: vi.fn() };
    }
    getSource(id: string) {
      return this.sources[id];
    }
    addLayer(layer: { id: string }) {
      this.layers.add(layer.id);
    }
    getLayer(id: string) {
      return this.layers.has(id) ? { id } : undefined;
    }
    getContainer() {
      return { clientWidth: 600 };
    }
    getCanvas() {
      return { style: {} as Record<string, string> };
    }
    getZoom() {
      return 6;
    }
    queryRenderedFeatures() {
      return this.rendered;
    }
    remove() {
      maps.removed++;
    }
  }
  return { FakeMap, maps };
});
type FakeMap = InstanceType<typeof FakeMap>;

vi.mock('maplibre-gl', () => ({
  Map: FakeMap,
  NavigationControl: class {},
  ScaleControl: class {},
  AttributionControl: class {},
  setWorkerUrl: vi.fn(),
}));
vi.mock('maplibre-gl/dist/maplibre-gl.css', () => ({}));

// ResizeObserver stand-in: tests decide when the container gets a size.
const observers: { cb: ResizeObserverCallback }[] = [];
class FakeResizeObserver {
  constructor(public cb: ResizeObserverCallback) {
    observers.push(this);
  }
  observe() {}
  disconnect() {}
}
function resizeAll(width: number, height: number) {
  for (const o of observers) o.cb([{ contentRect: { width, height } } as ResizeObserverEntry], o as unknown as ResizeObserver);
}

import JourneyMap from './JourneyMap';

const rows = timelineRows(TEST_STOPS, liveStatus());

beforeEach(() => {
  maps.created = [];
  maps.removed = 0;
  observers.length = 0;
  vi.stubGlobal('ResizeObserver', FakeResizeObserver);
});

async function ready(props: Partial<Parameters<typeof JourneyMap>[0]> = {}, strict = false) {
  const onSelect = vi.fn();
  const element = <JourneyMap rows={rows} live={liveStatus()} selected={null} flyToSelected={false} onSelect={onSelect} {...props} />;
  const view = render(strict ? <StrictMode>{element}</StrictMode> : element);
  await act(async () => resizeAll(600, 440));
  await waitFor(() => expect(maps.created.length - maps.removed).toBe(1));
  const map = maps.created[maps.created.length - 1];
  await act(async () => map.emit('style.load'));
  return { map, onSelect, view };
}

describe('JourneyMap', () => {
  it('waits for the container to have a size before creating the map', async () => {
    render(<JourneyMap rows={rows} live={null} selected={null} flyToSelected={false} onSelect={vi.fn()} />);
    await act(async () => resizeAll(0, 0));
    await new Promise((r) => setTimeout(r, 0));
    expect(maps.created).toHaveLength(0);
    await act(async () => resizeAll(600, 440));
    await waitFor(() => expect(maps.created).toHaveLength(1));
  });

  it('keeps a single live MapLibre instance under StrictMode and removes it on unmount', async () => {
    const { view } = await ready({}, true);
    expect(maps.created.length - maps.removed).toBe(1);
    view.unmount();
    expect(maps.created.length - maps.removed).toBe(0);
  });

  it('fits the whole route on load and again from the Fit route button', async () => {
    const { map } = await ready();
    expect(map.fitBounds).toHaveBeenCalledWith(
      [
        [75, 20],
        [77, 22],
      ],
      expect.objectContaining({ maxZoom: 10 }),
    );
    fireEvent.click(screen.getByRole('button', { name: /fit route/i }));
    expect(map.fitBounds).toHaveBeenCalledTimes(2);
  });

  it('draws the route, stations and a train marker for the selected date', async () => {
    const { map } = await ready();
    const stops = map.sources['jr-stops'].setData.mock.lastCall![0] as GeoJSON.FeatureCollection;
    expect(stops.features.map((f) => f.properties!.role)).toEqual(['origin', 'halt', 'pass', 'destination']);
    const train = map.sources['jr-train'].setData.mock.lastCall![0] as GeoJSON.FeatureCollection;
    expect(train.features).toHaveLength(1);
    expect(map.sources['jr-route'].setData).toHaveBeenCalled();
  });

  it('shows no train marker for a future journey', async () => {
    const live = liveStatus({ phase: 'future' });
    const { map } = await ready({ live });
    const train = map.sources['jr-train'].setData.mock.lastCall![0] as GeoJSON.FeatureCollection;
    expect(train.features).toHaveLength(0);
  });

  it('reports a clicked station and flies to a station selected in the timeline', async () => {
    const { map, onSelect, view } = await ready();
    map.rendered = [{ layer: { id: 'jr-halts' }, properties: { sequence: 2, name: 'Test Station TBBB', code: 'TBBB' } }];
    act(() => map.emit('click', { point: { x: 10, y: 10 } }));
    expect(onSelect).toHaveBeenCalledWith(2);

    view.rerender(<JourneyMap rows={rows} live={liveStatus()} selected={4} flyToSelected onSelect={onSelect} />);
    expect(map.setFilter).toHaveBeenLastCalledWith('jr-selected', ['==', ['get', 'sequence'], 4]);
    expect(map.flyTo).toHaveBeenCalledWith(expect.objectContaining({ center: [77, 22] }));
  });

  it('keeps overlays and explains a basemap tile failure', async () => {
    const { map } = await ready();
    act(() => map.emit('error', { sourceId: 'openmaptiles', error: new Error('tile failed') }));
    expect(screen.getByRole('status')).toHaveTextContent('Basemap tiles are unavailable');
    expect(map.layers.has('jr-route-line')).toBe(true);
    act(() => map.emit('data', { dataType: 'source', sourceId: 'openmaptiles', tile: {} }));
    expect(screen.queryByText(/Basemap tiles are unavailable/)).not.toBeInTheDocument();
  });

  it('resizes the existing map instead of creating another', async () => {
    const { map } = await ready();
    await act(async () => resizeAll(320, 340));
    expect(map.resize).toHaveBeenCalled();
    expect(maps.created).toHaveLength(1);
  });

  it('draws other trains at the coordinates the API returned, and labels the selected train', async () => {
    const { map } = await ready({ nearby: NEARBY_MIX });
    const data = map.sources['jr-nearby'].setData.mock.lastCall![0] as GeoJSON.FeatureCollection<GeoJSON.Point>;
    // The train without a position (and any that cannot be placed) is listed, not drawn.
    expect(data.features.map((f) => f.properties!.number)).toEqual(['90002', '90003', '90004']);
    expect(data.features[0].geometry.coordinates).toEqual([76.5, 21.5]);
    expect(data.features.map((f) => [f.properties!.relative, f.properties!.style])).toEqual([
      ['ahead', 'solid'],
      ['behind', 'hollow'], // timetable projection
      ['opposite', 'solid'],
    ]);
    expect(map.layers.has('jr-nearby-icon')).toBe(true);
    expect(map.layers.has('jr-train-label')).toBe(true);
    const train = map.sources['jr-train'].setData.mock.lastCall![0] as GeoJSON.FeatureCollection;
    expect(train.features[0].properties!.number).toBe('90001');
  });

  it('opens a popup for another train without changing the selection', async () => {
    const { map, onSelect } = await ready({ nearby: NEARBY_MIX });
    map.rendered = [{ layer: { id: 'jr-nearby-icon' }, properties: { number: '90004' } }];
    act(() => map.emit('click', { point: { x: 200, y: 260 } }));

    const popup = screen.getByRole('dialog', { name: 'Train 90004' });
    expect(popup).toHaveTextContent('Opposite direction · approaching');
    expect(popup).toHaveTextContent('Estimated');
    expect(screen.getByRole('link', { name: 'View train details' })).toHaveAttribute('href', '/trains/90004');
    expect(onSelect).not.toHaveBeenCalled();

    // Moving the map closes it.
    act(() => map.emit('movestart'));
    expect(screen.queryByRole('dialog', { name: 'Train 90004' })).not.toBeInTheDocument();
  });

  it('shows train names on hover, for other trains and the selected train', async () => {
    const { map, onSelect, view } = await ready({ nearby: NEARBY_MIX });
    view.rerender(<JourneyMap rows={rows} live={liveStatus()} selected={null} flyToSelected={false} onSelect={onSelect} nearby={NEARBY_MIX} trainName="Test Express" />);

    map.rendered = [{ layer: { id: 'jr-nearby-icon' }, properties: { number: '90002' } }];
    act(() => map.emit('mousemove', { point: { x: 50, y: 60 } }));
    expect(screen.getByText('90002 Test Train 90002 · Ahead')).toBeInTheDocument();

    map.rendered = [{ layer: { id: 'jr-train' }, properties: { number: '90001', label: 'Timetable projection' } }];
    act(() => map.emit('mousemove', { point: { x: 50, y: 60 } }));
    expect(screen.getByText('90001 Test Express · Timetable projection')).toBeInTheDocument();

    // Clicking the selected train's own marker selects no station.
    act(() => map.emit('click', { point: { x: 50, y: 60 } }));
    expect(onSelect).not.toHaveBeenCalled();
  });
});
