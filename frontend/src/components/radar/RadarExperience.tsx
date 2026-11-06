'use client';

import dynamic from 'next/dynamic';
import { useMemo, useState, useSyncExternalStore } from 'react';
import { Crosshair, Layers } from 'lucide-react';
import { INDIA_CENTER, homeView } from '@/lib/geo';
import { useRadarStore, type RadarView } from '@/store/radarStore';
import { FallbackMap, hasWebGL } from './FallbackMap';
import { GlobeErrorBoundary } from './GlobeErrorBoundary';
import { RadarPanel } from './RadarPanel';
import { LocationSymbol, TrainGlyph } from '@/components/ui/TrainGlyph';
import { CATEGORY_STYLES, LOCATION_LEGEND, TRAIN_CATEGORIES, filterTrains } from '@/lib/trains/categories';
import { useRadarData, useTrainRoute } from './useRadarData';
import Link from 'next/link';
import { CellFilterControls } from '@/components/cells/CellFilterControls';
import { CellAttribution } from '@/components/cells/CellNotes';
import { useCellOperators } from '@/components/cells/useCellOperators';
import { RADIO_STYLES } from '@/lib/cells/cells';

// WebGL engines only run in the browser; keep them out of the server bundle and the initial JS.
const MapView = dynamic(() => import('./map/MapView'), {
  ssr: false,
  loading: () => <GlobeLoading label="Loading map…" />,
});
const GlobeScene = dynamic(() => import('./globe/GlobeScene'), {
  ssr: false,
  loading: () => <GlobeLoading label="Loading 3D globe…" />,
});

const subscribeNoop = () => () => {};
const isWide = () => window.innerWidth >= 768;

/** "Other" and "Unknown" share a colour, so the legend lists them once. */
const LEGEND_CATEGORIES = TRAIN_CATEGORIES.filter((c) => c !== 'other');

const LAYER_OPTIONS: Record<RadarView, readonly (readonly [keyof ReturnType<typeof useRadarStore.getState>['layers'], string])[]> = {
  map: [
    ['corridors', 'Railway track (OpenStreetMap)'],
    ['network', 'Timetable connections'],
    ['stations', 'Stations & junctions'],
    ['trains', 'Train markers'],
    ['cells', 'Cell towers / cellular network'],
  ],
  globe: [
    ['network', 'Rail connections'],
    ['stations', 'Stations'],
    ['trains', 'Train markers'],
  ],
};

function GlobeLoading({ label }: { label: string }) {
  return (
    <div className="rv-radar-loading" role="status">
      <div className="text-center">
        <div className="rv-pulse-ring" aria-hidden />
        {label}
      </div>
    </div>
  );
}

function LegendLine({ color, dashed, label }: { color: string; dashed?: boolean; label: string }) {
  return (
    <div className="text-muted-rv">
      <span className="rv-legend-line" style={{ borderTopColor: color, borderTopStyle: dashed ? 'dashed' : 'solid' }} />
      {label}
    </div>
  );
}

export function RadarExperience() {
  const categories = useRadarStore((s) => s.categories);
  const selectedTrain = useRadarStore((s) => s.selectedTrain);
  const focusOn = useRadarStore((s) => s.focusOn);
  const toggleLayer = useRadarStore((s) => s.toggleLayer);
  const layers = useRadarStore((s) => s.layers);
  const view = useRadarStore((s) => s.view);
  const setView = useRadarStore((s) => s.setView);
  const cellFilters = useRadarStore((s) => s.cellFilters);
  const setCellFilters = useRadarStore((s) => s.setCellFilters);
  const cellOperators = useCellOperators(layers.cells && view === 'map');
  const { outlines, network, overview, trains, refreshedAt } = useRadarData();
  const route = useTrainRoute(selectedTrain);
  // null on the server / first hydration pass, then the real capability.
  const detected = useSyncExternalStore<boolean | null>(subscribeNoop, hasWebGL, () => null);
  const [engineFailed, setEngineFailed] = useState(false);
  const [basemapFailed, setBasemapFailed] = useState(false);
  const webgl = engineFailed ? false : detected;
  const [showLayers, setShowLayers] = useState(false);
  // Legend starts open on desktop and collapsed on phones; the user can toggle it either way.
  const wide = useSyncExternalStore(subscribeNoop, isWide, () => true);
  const [legendToggle, setLegendToggle] = useState<boolean | null>(null);
  const legendOpen = legendToggle ?? wide;

  const allTrains = useMemo(() => trains.data?.data ?? [], [trains.data]);
  // One filtered list feeds the map, the globe, the fallback and the panel list.
  const trainList = useMemo(() => filterTrains(allTrains, categories), [allTrains, categories]);
  const fallback = (
    <div className="position-absolute top-0 start-0 end-0 bottom-0">
      <FallbackMap network={network.data} india={outlines.india} trains={trainList} />
    </div>
  );

  return (
    <section className="rv-radar" aria-label="Live Radar">
      <div className="rv-radar-canvas">
        {webgl === null ? (
          <GlobeLoading label="Preparing radar…" />
        ) : !webgl ? (
          fallback
        ) : view === 'map' ? (
          <GlobeErrorBoundary fallback={fallback} onError={() => setEngineFailed(true)}>
            <MapView
              india={outlines.india}
              network={network.data}
              trains={trainList}
              route={route}
              onFatal={() => setEngineFailed(true)}
              onBasemapError={setBasemapFailed}
            />
          </GlobeErrorBoundary>
        ) : (
          <GlobeErrorBoundary fallback={fallback} onError={() => setEngineFailed(true)}>
            <GlobeScene
              land={outlines.land}
              india={outlines.india}
              network={network.data}
              trains={trainList}
              route={route?.geometry.geometry.coordinates ?? null}
            />
          </GlobeErrorBoundary>
        )}
        {webgl && network.loading && (
          <div className="position-absolute bottom-0 start-50 translate-middle-x mb-4 small text-muted-rv">Loading railway network…</div>
        )}
      </div>

      <RadarPanel
        overview={overview}
        network={network}
        trains={trains}
        visible={trainList}
        refreshedAt={refreshedAt}
        route={route}
        webgl={webgl}
        basemapFailed={webgl === true && view === 'map' && basemapFailed}
      />

      <div className="rv-radar-toolbar">
        <button
          type="button"
          className="rv-icon-btn rv-glass"
          title="Recentre on India"
          aria-label="Recentre on India"
          onClick={() => {
            const home = homeView(window.innerWidth);
            // The map keeps India clear of the panel with padding; the globe offsets its camera instead.
            if (view === 'map') focusOn(INDIA_CENTER.lat, INDIA_CENTER.lng, home.distance, home.zoom);
            else focusOn(home.lat, home.lng, home.distance, home.zoom);
          }}
        >
          <Crosshair size={17} />
        </button>
        <div className="position-relative">
          <button
            type="button"
            className="rv-icon-btn rv-glass"
            aria-expanded={showLayers}
            aria-label="Map layers"
            title="Map layers"
            onClick={() => setShowLayers((v) => !v)}
          >
            <Layers size={17} />
          </button>
          {showLayers && (
            <div className="rv-glass position-absolute end-0 mt-2 p-3 rv-layers-menu">
              {webgl && (
                <div className="mb-2">
                  <div className="rv-stat-label mb-1">View</div>
                  <div className="btn-group btn-group-sm w-100" role="group" aria-label="Radar view">
                    {(
                      [
                        ['map', 'Map'],
                        ['globe', '3D globe'],
                      ] as const
                    ).map(([key, label]) => (
                      <button
                        key={key}
                        type="button"
                        className={`btn ${view === key ? 'btn-rv' : 'btn-rv-ghost'}`}
                        aria-pressed={view === key}
                        onClick={() => setView(key)}
                      >
                        {label}
                      </button>
                    ))}
                  </div>
                </div>
              )}
              <div className="rv-stat-label mb-1">Layers</div>
              {LAYER_OPTIONS[view].map(([key, label]) => (
                <label key={key} className="rv-toggle">
                  {label}
                  <input type="checkbox" className="form-check-input m-0" checked={layers[key]} onChange={() => toggleLayer(key)} />
                </label>
              ))}
              {view === 'map' && layers.cells && (
                <div className="mt-2 pt-2 border-top border-secondary-subtle">
                  <CellFilterControls filters={cellFilters} onChange={setCellFilters} operators={cellOperators} showQuality={false} />
                  <Link href="/cell-towers" className="small d-inline-block mt-1">
                    Cell towers explorer
                  </Link>
                </div>
              )}
            </div>
          )}
        </div>
      </div>

      <details
        className="rv-radar-legend rv-glass"
        aria-label="Legend"
        open={legendOpen}
        onToggle={(e) => setLegendToggle(e.currentTarget.open)}
      >
        <summary className="fw-semibold text-body">Legend</summary>
        <div className="rv-legend-heading">Train category (marker colour)</div>
        <div className="rv-legend-grid">
          {LEGEND_CATEGORIES.map((c) => (
            <div key={c} className="text-muted-rv rv-legend-item">
              <TrainGlyph category={c} location={null} size={18} />
              {c === 'unknown' ? 'Other / Unknown' : CATEGORY_STYLES[c].label}
            </div>
          ))}
        </div>
        <div className="rv-legend-heading">Train position source (badge)</div>
        <div className="rv-legend-grid">
          {(['reported', 'estimated', 'scheduled', 'unknown'] as const).map((type) => (
            <div key={type} className="text-muted-rv rv-legend-item">
              <LocationSymbol location={type} size={12} />
              {LOCATION_LEGEND[type]}
            </div>
          ))}
        </div>
        {view === 'map' && webgl ? (
          <>
            <div className="rv-legend-heading">Network</div>
            <LegendLine color="#22d3ee" label="Railway track (OpenStreetMap)" />
            <LegendLine color="#60a5fa" dashed label="Timetable connection (2016, straight)" />
            <LegendLine color="#fde68a" label="Selected train's route" />
            <div className="text-muted-rv">
              <span className="rv-legend-dot rv-legend-junction" />
              Junction
              <span className="rv-legend-dot ms-3" style={{ background: '#7cc8f0' }} />
              Station
            </div>
            {layers.cells && (
              <>
                <div className="rv-legend-heading">Cell locations (estimated, not live)</div>
                <div className="rv-legend-grid">
                  {(['GSM', 'UMTS', 'LTE', 'NR'] as const).map((r) => (
                    <div key={r} className="text-muted-rv rv-legend-item">
                      <span className="rv-legend-dot" style={{ background: RADIO_STYLES[r].color }} />
                      {RADIO_STYLES[r].label}
                    </div>
                  ))}
                </div>
                <div className="text-faint small">
                  Fainter dot = lower quality label. Hollow ring = location rounded to about 1 km by the source, not a tower site. Dashed circle =
                  approximate estimated range, not coverage.
                </div>
                <CellAttribution className="mt-1" />
              </>
            )}
          </>
        ) : (
          <div className="text-faint mt-1">
            {view === 'globe' && webgl ? 'Sphere = category, ring = position source. ' : ''}Lines connect consecutive timetable points.
          </div>
        )}
      </details>
    </section>
  );
}
