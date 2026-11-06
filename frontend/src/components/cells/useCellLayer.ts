'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import type { GeoJSONSource, Map as MapLibreMap, MapMouseEvent } from 'maplibre-gl';
import { api } from '@/lib/api/client';
import { ApiError, describeError } from '@/lib/api/errors';
import type { CellLocation, CellLocationsResponse } from '@/lib/api/types';
import { CELL_MIN_ZOOM, cellsGeoJSON, filterParams, rangeCircle, type CellFilters } from '@/lib/cells/cells';
import { CELL_HIT_LAYERS, CELL_RANGE_SOURCE, CELL_SOURCE, addCellLayers, setCellLayersVisible } from './cellLayers';

export type CellLayerStatus = 'off' | 'zoom' | 'loading' | 'ready' | 'empty' | 'error' | 'unavailable';

export interface CellLayerState {
  status: CellLayerStatus;
  error: string | null;
  count: number;
  truncated: boolean;
  selected: CellLocation | null;
  select: (cell: CellLocation | null) => void;
  /** Several cells under one click (rounded coordinates often coincide): the user picks one. */
  stack: CellLocation[] | null;
  clearStack: () => void;
  reload: () => void;
}

interface Options {
  enabled: boolean;
  filters: CellFilters;
  /** Layers drawn above the cells (trains, stations): a click on one of them is not a cell click. */
  blockingLayers?: readonly string[];
  /** Add cell layers below this layer id. */
  beforeId?: string;
  minZoom?: number;
}

const EMPTY: GeoJSON.FeatureCollection = { type: 'FeatureCollection', features: [] };
const DEBOUNCE_MS = 250;

function setData(map: MapLibreMap, id: string, data: GeoJSON.GeoJSON) {
  (map.getSource(id) as GeoJSONSource | undefined)?.setData(data);
}

/**
 * Stored cell locations for the visible map area: fetched on pan/zoom from city zoom up, clustered when zoomed out,
 * with a dashed ring for the selected cell's estimated range. `map` must have finished loading its style.
 */
export function useCellLayer(map: MapLibreMap | null, { enabled, filters, blockingLayers = [], beforeId, minZoom = CELL_MIN_ZOOM }: Options): CellLayerState {
  const [status, setStatus] = useState<CellLayerStatus>('off');
  const [error, setError] = useState<string | null>(null);
  const [count, setCount] = useState(0);
  const [truncated, setTruncated] = useState(false);
  const cells = useRef<Map<number, CellLocation>>(new Map());
  const [reloadKey, setReloadKey] = useState(0);
  const current = useRef({ enabled, blockingLayers });
  useEffect(() => {
    current.current = { enabled, blockingLayers };
  });

  // A selection belongs to the filters it was made under: changing them, or switching the layer off, drops it.
  const filterKey = JSON.stringify(filters);
  const selectionKey = `${enabled}|${filterKey}`;
  const [selection, setSelection] = useState<{ cell: CellLocation; key: string } | null>(null);
  const selected = selection && selection.key === selectionKey ? selection.cell : null;
  const [stackState, setStackState] = useState<{ cells: CellLocation[]; key: string } | null>(null);
  const stack = stackState && stackState.key === selectionKey ? stackState.cells : null;
  const select = useCallback(
    (cell: CellLocation | null) => {
      setSelection(cell ? { cell, key: selectionKey } : null);
      setStackState(null);
    },
    [selectionKey],
  );
  const showStack = useCallback((list: CellLocation[]) => {
    setSelection(null);
    setStackState({ cells: list, key: selectionKey });
  }, [selectionKey]);

  // Layers exist whenever there is a map; visibility follows `enabled`.
  useEffect(() => {
    if (!map) return;
    addCellLayers(map, beforeId);
    setCellLayersVisible(map, enabled);
  }, [map, enabled, beforeId]);

  // Highlight ring and estimated-range ring follow the selection.
  useEffect(() => {
    if (!map || !map.getLayer('rv-cell-selected')) return;
    map.setFilter('rv-cell-selected', ['==', ['get', 'id'], selected?.id ?? -1]);
    setData(
      map,
      CELL_RANGE_SOURCE,
      selected?.estimated_range_m ? { type: 'FeatureCollection', features: [rangeCircle(selected.longitude, selected.latitude, selected.estimated_range_m)] } : EMPTY,
    );
  }, [map, selected]);

  // Viewport fetches.
  useEffect(() => {
    if (!map || !enabled) return;
    let controller: AbortController | null = null;
    let timer: ReturnType<typeof setTimeout> | undefined;
    const params = filterParams(JSON.parse(filterKey) as CellFilters);

    const load = () => {
      controller?.abort();
      if (map.getZoom() < minZoom) {
        setData(map, CELL_SOURCE, EMPTY);
        cells.current = new Map();
        setCount(0);
        setStatus('zoom');
        return;
      }
      const b = map.getBounds();
      const bbox = [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()].map((v) => v.toFixed(4)).join(',');
      const own = new AbortController();
      controller = own;
      setStatus('loading');
      api
        .get<CellLocationsResponse>('/cell-locations', { params: { ...params, bbox }, signal: own.signal })
        .then(({ data }) => {
          if (own.signal.aborted) return;
          cells.current = new Map(data.data.map((c) => [c.id, c]));
          setData(map, CELL_SOURCE, cellsGeoJSON(data.data));
          setCount(data.data.length);
          setTruncated(Boolean(data.meta.truncated));
          setError(null);
          setStatus(data.data.length ? 'ready' : 'empty');
        })
        .catch((e: unknown) => {
          if (own.signal.aborted) return;
          setData(map, CELL_SOURCE, EMPTY);
          setError(describeError(e));
          setStatus(e instanceof ApiError && e.status === 503 ? 'unavailable' : 'error');
        });
    };
    const schedule = () => {
      clearTimeout(timer);
      timer = setTimeout(load, DEBOUNCE_MS);
    };

    load();
    map.on('moveend', schedule);
    return () => {
      clearTimeout(timer);
      controller?.abort();
      map.off('moveend', schedule);
    };
  }, [map, enabled, filterKey, minZoom, reloadKey]);

  // Clicks: a cluster zooms in, a cell is selected, overlapping cells open a list.
  useEffect(() => {
    if (!map) return;
    const onClick = (e: MapMouseEvent) => {
      if (!current.current.enabled) return;
      const blocking = current.current.blockingLayers.filter((id) => map.getLayer(id) && map.getLayoutProperty(id, 'visibility') !== 'none');
      if (blocking.length && map.queryRenderedFeatures(e.point, { layers: blocking }).length) return;
      const hits = map.queryRenderedFeatures(e.point, { layers: CELL_HIT_LAYERS.filter((id) => map.getLayer(id)) });
      const hit = hits[0];
      if (!hit) return;
      const props = hit.properties as Record<string, number>;
      if (hit.layer.id === 'rv-cell-clusters') {
        const [lng, lat] = (hit.geometry as GeoJSON.Point).coordinates;
        void (map.getSource(CELL_SOURCE) as GeoJSONSource)
          .getClusterExpansionZoom(Number(props.cluster_id))
          .then((z) => map.easeTo({ center: [lng, lat], zoom: Math.min(z + 0.2, 16) }))
          .catch(() => undefined);
        return;
      }
      const ids = [...new Set(hits.filter((h) => h.layer.id === 'rv-cells').map((h) => Number((h.properties as Record<string, number>).id)))];
      const picked = ids.map((id) => cells.current.get(id)).filter((c): c is CellLocation => c !== undefined);
      if (picked.length > 1) showStack(picked);
      else select(picked[0] ?? null);
    };
    map.on('click', onClick);
    return () => {
      map.off('click', onClick);
    };
  }, [map, select, showStack]);

  return {
    status: enabled ? status : 'off',
    error,
    count,
    truncated,
    selected,
    select,
    stack,
    clearStack: () => setStackState(null),
    reload: () => setReloadKey((k) => k + 1),
  };
}
