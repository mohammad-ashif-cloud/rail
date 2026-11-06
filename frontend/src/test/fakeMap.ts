import { vi } from 'vitest';

type Handler = (e: unknown) => void;

/** Records what map code does to a MapLibre map. Use with vi.mock('maplibre-gl', ...) via `maplibreMock()`. */
export class FakeMap {
  static created: FakeMap[] = [];
  handlers: Record<string, Handler[]> = {};
  sources: Record<string, { options: Record<string, unknown>; setData: ReturnType<typeof vi.fn>; getClusterExpansionZoom: ReturnType<typeof vi.fn> }> = {};
  /** Layer ids in draw order, with their spec. */
  layerOrder: string[] = [];
  layerSpecs: Record<string, Record<string, unknown>> = {};
  layout: Record<string, Record<string, unknown>> = {};
  filters: Record<string, unknown> = {};
  zoom = 11;
  bounds = { west: 77.0, south: 28.5, east: 77.3, north: 28.7 };
  /** Features returned by queryRenderedFeatures, per layer id. */
  rendered: Record<string, unknown[]> = {};
  easeTo = vi.fn();
  flyTo = vi.fn();
  fitBounds = vi.fn();
  setPadding = vi.fn();
  setPaintProperty = vi.fn();
  touchZoomRotate = { disableRotation: vi.fn() };
  removed = false;

  constructor(public options: Record<string, unknown> = {}) {
    FakeMap.created.push(this);
  }
  on(event: string, handler: Handler) {
    (this.handlers[event] ??= []).push(handler);
    return this;
  }
  once(event: string, handler: Handler) {
    return this.on(event, handler);
  }
  off(event: string, handler: Handler) {
    this.handlers[event] = (this.handlers[event] ?? []).filter((h) => h !== handler);
    return this;
  }
  emit(event: string, e: unknown = {}) {
    for (const h of [...(this.handlers[event] ?? [])]) h(e);
  }
  addControl() {}
  setMissingStyleImageResolver() {}
  hasImage() {
    return false;
  }
  addSource(id: string, options: Record<string, unknown>) {
    this.sources[id] = { options, setData: vi.fn(), getClusterExpansionZoom: vi.fn().mockResolvedValue(14) };
  }
  getSource(id: string) {
    return this.sources[id];
  }
  addLayer(layer: { id: string } & Record<string, unknown>, beforeId?: string) {
    this.layerSpecs[layer.id] = layer;
    const at = beforeId ? this.layerOrder.indexOf(beforeId) : -1;
    if (at >= 0) this.layerOrder.splice(at, 0, layer.id);
    else this.layerOrder.push(layer.id);
  }
  getLayer(id: string) {
    return this.layerSpecs[id] ? { id } : undefined;
  }
  setLayoutProperty(id: string, key: string, value: unknown) {
    (this.layout[id] ??= {})[key] = value;
  }
  getLayoutProperty(id: string, key: string) {
    return this.layout[id]?.[key];
  }
  setFilter(id: string, filter: unknown) {
    this.filters[id] = filter;
  }
  getZoom() {
    return this.zoom;
  }
  getCenter() {
    return { lng: (this.bounds.west + this.bounds.east) / 2, lat: (this.bounds.south + this.bounds.north) / 2 };
  }
  getBounds() {
    const b = this.bounds;
    return { getWest: () => b.west, getSouth: () => b.south, getEast: () => b.east, getNorth: () => b.north };
  }
  getContainer() {
    return { clientWidth: 800, querySelector: () => null };
  }
  getCanvas() {
    return { style: {} as Record<string, string> };
  }
  queryRenderedFeatures(_point: unknown, options?: { layers?: string[] }) {
    return (options?.layers ?? Object.keys(this.rendered)).flatMap((id) => this.rendered[id] ?? []);
  }
  remove() {
    this.removed = true;
  }
}

export function maplibreMock() {
  return {
    Map: FakeMap,
    NavigationControl: class {},
    ScaleControl: class {},
    AttributionControl: class {},
    setWorkerUrl: vi.fn(),
  };
}
