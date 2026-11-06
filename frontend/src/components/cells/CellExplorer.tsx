'use client';

import 'maplibre-gl/dist/maplibre-gl.css';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import type { Map as MapLibreMap } from 'maplibre-gl';
import { LocateFixed, Search } from 'lucide-react';
import { api } from '@/lib/api/client';
import { ApiError, describeError } from '@/lib/api/errors';
import type { CellLocation, CellLocationsResponse, CellRegion, CellStatistics } from '@/lib/api/types';
import { ACQUISITIONS, ACQUISITION_LABELS, NO_CELL_FILTERS, QUALITY_LABELS, RADIO_STYLES, filterParams, formatSourceDate, operatorLabel, type CellFilters } from '@/lib/cells/cells';
import { MAP_WORKER_URL } from '@/lib/map/config';
import { railverseStyle } from '@/components/radar/map/railverseStyle';
import { StateMessage } from '@/components/ui/StateMessage';
import { CellDetails, CellStack } from './CellDetails';
import { CellFilterControls } from './CellFilterControls';
import { CellAttribution, CellLayerStatusLine, CellLimitations } from './CellNotes';
import { useCellLayer } from './useCellLayer';
import { useCellOperators } from './useCellOperators';

/** Initial view: central Delhi at city zoom. A camera position only; all cells come from the API. */
const START = { lng: 77.15, lat: 28.62, zoom: 10.2 };

type Load<T> = { data: T | null; error: string | null; loading: boolean; unavailable?: boolean };

function useStatistics(region: string | null) {
  const [stats, setStats] = useState<Load<CellStatistics>>({ data: null, error: null, loading: true });
  useEffect(() => {
    const controller = new AbortController();
    api
      .get<{ data: CellStatistics }>('/cell-locations/statistics', { params: region ? { region } : {}, signal: controller.signal })
      .then((r) => setStats({ data: r.data.data, error: null, loading: false }))
      .catch((e) => {
        if (controller.signal.aborted) return;
        setStats({ data: null, error: describeError(e), loading: false, unavailable: e instanceof ApiError && e.status === 503 });
      });
    return () => controller.abort();
  }, [region]);
  return stats;
}

function useRegions(): CellRegion[] | null {
  const [regions, setRegions] = useState<CellRegion[] | null>(null);
  useEffect(() => {
    const controller = new AbortController();
    api
      .get<{ data: CellRegion[] }>('/cell-locations/regions', { signal: controller.signal })
      .then((r) => setRegions(r.data.data))
      .catch(() => undefined);
    return () => controller.abort();
  }, []);
  return regions;
}

function ResultList({ cells, selected, onPick }: { cells: CellLocation[]; selected: CellLocation | null; onPick: (c: CellLocation) => void }) {
  return (
    <ul className="list-unstyled d-grid gap-1 mb-0 mt-2">
      {cells.map((c) => (
        <li key={c.id}>
          <button type="button" className="rv-cell-result small" aria-current={selected?.id === c.id} onClick={() => onPick(c)}>
            <span className="rv-legend-dot me-1" style={{ background: RADIO_STYLES[c.radio_type].color }} aria-hidden />
            <span className="rv-mono">
              {c.radio_type} {c.cell_id}
            </span>{' '}
            <span className="text-muted-rv">
              · {operatorLabel(c)} · {c.area_code_type} {c.area_code}
              {c.distance_km !== undefined && ` · ${c.distance_km.toFixed(2)} km`} · {QUALITY_LABELS[c.quality].label}
            </span>
          </button>
        </li>
      ))}
    </ul>
  );
}

export function CellExplorer() {
  const container = useRef<HTMLDivElement>(null);
  const [map, setMap] = useState<MapLibreMap | null>(null);
  const [mapFailed, setMapFailed] = useState(false);
  const [filters, setFilters] = useState<CellFilters>(NO_CELL_FILTERS);
  const stats = useStatistics(filters.region ?? null);
  const regions = useRegions();
  const operators = useCellOperators(!stats.unavailable, filters.region ?? undefined);
  const layer = useCellLayer(map, { enabled: !stats.unavailable, filters, minZoom: 8 });

  const [cellId, setCellId] = useState('');
  const [search, setSearch] = useState<Load<CellLocation[]>>({ data: null, error: null, loading: false });
  const [nearbyInput, setNearbyInput] = useState({ latitude: '', longitude: '', radius: '2' });
  const [nearby, setNearby] = useState<Load<CellLocation[]>>({ data: null, error: null, loading: false });

  useEffect(() => {
    let cancelled = false;
    let instance: MapLibreMap | null = null;
    void import('maplibre-gl')
      .then((maplibre) => {
        if (cancelled || !container.current) return;
        maplibre.setWorkerUrl(MAP_WORKER_URL);
        try {
          instance = new maplibre.Map({
            container: container.current,
            style: railverseStyle(),
            center: [START.lng, START.lat],
            zoom: START.zoom,
            minZoom: 5,
            maxZoom: 16,
            attributionControl: false,
            dragRotate: false,
            pitchWithRotate: false,
          });
        } catch {
          setMapFailed(true);
          return;
        }
        instance.touchZoomRotate.disableRotation();
        instance.addControl(new maplibre.NavigationControl({ showCompass: false }), 'top-left');
        instance.addControl(new maplibre.AttributionControl({ compact: true }), 'bottom-left');
        const loaded = instance;
        loaded.once('style.load', () => !cancelled && setMap(loaded));
      })
      .catch(() => setMapFailed(true));
    return () => {
      cancelled = true;
      instance?.remove();
      setMap(null);
    };
  }, []);

  const pick = (cell: CellLocation) => {
    layer.select(cell);
    map?.flyTo({ center: [cell.longitude, cell.latitude], zoom: Math.max(map.getZoom(), 14) });
  };

  const runSearch = (e: FormEvent) => {
    e.preventDefault();
    if (!/^\d{1,11}$/.test(cellId.trim())) {
      setSearch({ data: null, error: 'Enter a numeric Cell ID.', loading: false });
      return;
    }
    setSearch({ data: null, error: null, loading: true });
    api
      .get<CellLocationsResponse>('/cell-locations', { params: { ...filterParams(filters), cell_id: cellId.trim(), limit: 50 } })
      .then((r) => setSearch({ data: r.data.data, error: null, loading: false }))
      .catch((err) => setSearch({ data: null, error: describeError(err), loading: false }));
  };

  const runNearby = (e: FormEvent) => {
    e.preventDefault();
    setNearby({ data: null, error: null, loading: true });
    api
      .get<CellLocationsResponse>('/cell-locations/nearby', {
        params: { ...filterParams(filters), latitude: nearbyInput.latitude, longitude: nearbyInput.longitude, radius_km: nearbyInput.radius, limit: 50 },
      })
      .then((r) => setNearby({ data: r.data.data, error: null, loading: false }))
      .catch((err) => setNearby({ data: null, error: describeError(err), loading: false }));
  };

  const useMapCentre = () => {
    if (!map) return;
    const c = map.getCenter();
    setNearbyInput((v) => ({ ...v, latitude: c.lat.toFixed(5), longitude: c.lng.toFixed(5) }));
  };

  if (stats.unavailable) {
    return <StateMessage tone="error" title="Cell location data is not available" description="This server has the cell-location data feature switched off." />;
  }

  const s = stats.data;

  return (
    <>
      <div className="row g-3">
        <div className="col-lg-8">
          <div className="rv-cell-map">
            {mapFailed ? (
              <StateMessage tone="error" title="The map could not start" description="Your browser may not support WebGL. Search and nearby lookup still work." />
            ) : (
              <div ref={container} style={{ position: 'absolute', inset: 0 }} role="region" aria-label="Map of estimated cell locations" />
            )}
            {layer.stack && (
              <div className="rv-cell-map-card rv-glass">
                <CellStack cells={layer.stack} onPick={layer.select} onClose={layer.clearStack} />
              </div>
            )}
            {layer.selected && (
              <div className="rv-cell-map-card rv-glass">
                <CellDetails cell={layer.selected} onClose={() => layer.select(null)} />
              </div>
            )}
          </div>
          <div className="mt-2 d-flex flex-wrap justify-content-between gap-2">
            <CellLayerStatusLine {...layer} onRetry={layer.reload} />
            <CellAttribution />
          </div>
        </div>

        <aside className="col-lg-4 d-grid gap-3 align-content-start">
          <section className="rv-card rv-card-tight" aria-labelledby="cell-filters">
            <h2 id="cell-filters" className="h6">
              Filters
            </h2>
            <CellFilterControls filters={filters} onChange={setFilters} operators={operators} regions={regions} showSources />
          </section>

          <section className="rv-card rv-card-tight" aria-labelledby="cell-search">
            <h2 id="cell-search" className="h6">
              Search by Cell ID
            </h2>
            <form onSubmit={runSearch} className="d-flex gap-2">
              <input
                className="form-control form-control-sm"
                inputMode="numeric"
                placeholder="e.g. 12345678"
                aria-label="Cell ID"
                value={cellId}
                onChange={(e) => setCellId(e.target.value)}
              />
              <button type="submit" className="btn btn-sm btn-rv" aria-label="Search cell ID">
                <Search size={15} />
              </button>
            </form>
            {search.loading && <div className="small text-muted-rv mt-2" role="status">Searching…</div>}
            {search.error && <div className="small text-danger mt-2" role="alert">{search.error}</div>}
            {search.data && search.data.length === 0 && <div className="small text-muted-rv mt-2" role="status">No stored cell has that ID (with these filters).</div>}
            {search.data && search.data.length > 0 && <ResultList cells={search.data} selected={layer.selected} onPick={pick} />}
          </section>

          <section className="rv-card rv-card-tight" aria-labelledby="cell-nearby">
            <h2 id="cell-nearby" className="h6">
              Nearby cells
            </h2>
            <form onSubmit={runNearby} className="d-grid gap-2">
              <div className="d-flex gap-2">
                <input className="form-control form-control-sm" aria-label="Latitude" placeholder="Latitude" required inputMode="decimal"
                  value={nearbyInput.latitude} onChange={(e) => setNearbyInput((v) => ({ ...v, latitude: e.target.value }))} />
                <input className="form-control form-control-sm" aria-label="Longitude" placeholder="Longitude" required inputMode="decimal"
                  value={nearbyInput.longitude} onChange={(e) => setNearbyInput((v) => ({ ...v, longitude: e.target.value }))} />
              </div>
              <div className="d-flex gap-2 align-items-center">
                <label className="small text-muted-rv d-flex align-items-center gap-1 mb-0">
                  Radius
                  <select className="form-select form-select-sm" value={nearbyInput.radius} onChange={(e) => setNearbyInput((v) => ({ ...v, radius: e.target.value }))}>
                    {['0.5', '1', '2', '5', '10'].map((r) => (
                      <option key={r} value={r}>
                        {r} km
                      </option>
                    ))}
                  </select>
                </label>
                <button type="button" className="btn btn-sm btn-rv-ghost ms-auto" onClick={useMapCentre} disabled={!map}>
                  <LocateFixed size={14} /> Map centre
                </button>
                <button type="submit" className="btn btn-sm btn-rv">
                  Find
                </button>
              </div>
            </form>
            {nearby.loading && <div className="small text-muted-rv mt-2" role="status">Looking up…</div>}
            {nearby.error && <div className="small text-danger mt-2" role="alert">{nearby.error}</div>}
            {nearby.data && nearby.data.length === 0 && <div className="small text-muted-rv mt-2" role="status">No stored cell locations within that radius.</div>}
            {nearby.data && nearby.data.length > 0 && <ResultList cells={nearby.data} selected={layer.selected} onPick={pick} />}
          </section>
        </aside>
      </div>

      <div className="row g-3 mt-1">
        <section className="col-md-6" aria-labelledby="cell-dataset">
          <div className="rv-card h-100">
            <h2 id="cell-dataset" className="h6">
              Dataset
            </h2>
            {stats.loading && <div className="small text-muted-rv" role="status">Loading dataset figures…</div>}
            {stats.error && <div className="small text-danger" role="alert">{stats.error}</div>}
            {s && (
              <dl className="rv-cell-dl small">
                <div>
                  <dt>Area</dt>
                  <dd>{s.region.name}</dd>
                </div>
                <div>
                  <dt>Stored cell locations</dt>
                  <dd className="rv-mono">{s.total_cells.toLocaleString('en-IN')}</dd>
                </div>
                {s.by_radio.map((r) => (
                  <div key={r.radio_type}>
                    <dt>{RADIO_STYLES[r.radio_type]?.label ?? r.radio_type}</dt>
                    <dd className="rv-mono">{r.count.toLocaleString('en-IN')}</dd>
                  </div>
                ))}
                {ACQUISITIONS.filter((a) => s.by_acquisition?.[a]).map((a) => (
                  <div key={a}>
                    <dt>Source: {ACQUISITION_LABELS[a].label}</dt>
                    <dd className="rv-mono">{(s.by_acquisition[a] ?? 0).toLocaleString('en-IN')}</dd>
                  </div>
                ))}
                <div>
                  <dt>Most recent retrieval</dt>
                  <dd>{s.newest_retrieval ? formatSourceDate(s.newest_retrieval) : 'None'}</dd>
                </div>
                <div>
                  <dt>Dataset snapshot</dt>
                  <dd>{s.last_import?.snapshot_date ?? 'No import yet'}</dd>
                </div>
                <div>
                  <dt>Most recent cell update in the data</dt>
                  <dd>{formatSourceDate(s.freshness.newest_source_update)}</dd>
                </div>
              </dl>
            )}
            {s && (
              <p className="small text-faint mb-0 mt-2">
                {s.region.boundary_note} {s.freshness.note} Area-search and single-lookup records have coordinates rounded to about 1 km
                (hollow rings on the map): approximate areas, not tower sites.
              </p>
            )}
          </div>
        </section>
        <section className="col-md-6" aria-labelledby="cell-limits">
          <div className="rv-card h-100">
            <h2 id="cell-limits" className="h6">
              What this data is (and is not)
            </h2>
            <CellLimitations />
            <CellAttribution className="mt-2" />
          </div>
        </section>
      </div>
    </>
  );
}
