'use client';

import dynamic from 'next/dynamic';
import { useMemo, useState, useSyncExternalStore } from 'react';
import { Crosshair, Layers } from 'lucide-react';
import { homeView } from '@/lib/geo';
import { useRadarStore } from '@/store/radarStore';
import { FallbackMap, hasWebGL } from './FallbackMap';
import { GlobeErrorBoundary } from './GlobeErrorBoundary';
import { RadarPanel } from './RadarPanel';
import { LOCATION_COLORS } from './globe/TrainMarkers';
import { useRadarData, useTrainRoute } from './useRadarData';

// Three.js only runs in the browser; keep it out of the server bundle and the initial JS.
const GlobeScene = dynamic(() => import('./globe/GlobeScene'), {
  ssr: false,
  loading: () => <GlobeLoading label="Loading 3D globe…" />,
});

const subscribeNoop = () => () => {};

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

export function RadarExperience() {
  const trainType = useRadarStore((s) => s.trainType);
  const selectedTrain = useRadarStore((s) => s.selectedTrain);
  const focusOn = useRadarStore((s) => s.focusOn);
  const toggleLayer = useRadarStore((s) => s.toggleLayer);
  const layers = useRadarStore((s) => s.layers);
  const { outlines, network, overview, trains, refreshedAt } = useRadarData(trainType);
  const route = useTrainRoute(selectedTrain);
  // null on the server / first hydration pass, then the real capability.
  const detected = useSyncExternalStore<boolean | null>(subscribeNoop, hasWebGL, () => null);
  const [globeFailed, setGlobeFailed] = useState(false);
  const webgl = globeFailed ? false : detected;
  const [showLayers, setShowLayers] = useState(false);

  const trainList = useMemo(() => trains.data?.data ?? [], [trains.data]);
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
        ) : webgl ? (
          <GlobeErrorBoundary fallback={fallback} onError={() => setGlobeFailed(true)}>
            <GlobeScene
              land={outlines.land}
              india={outlines.india}
              network={network.data}
              trains={trainList}
              route={route?.geometry.geometry.coordinates ?? null}
            />
          </GlobeErrorBoundary>
        ) : (
          fallback
        )}
        {webgl && network.loading && (
          <div className="position-absolute bottom-0 start-50 translate-middle-x mb-4 small text-muted-rv">Loading railway network…</div>
        )}
      </div>

      <RadarPanel
        overview={overview}
        network={network}
        trains={trains}
        refreshedAt={refreshedAt}
        route={route}
        webgl={webgl}
      />

      <div className="rv-radar-toolbar">
        <button
          type="button"
          className="rv-icon-btn rv-glass"
          title="Recentre on India"
          aria-label="Recentre on India"
          onClick={() => {
            const view = homeView(window.innerWidth);
            focusOn(view.lat, view.lng, view.distance);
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
            <div className="rv-glass position-absolute end-0 mt-2 p-3" style={{ width: 210 }}>
              {(
                [
                  ['network', 'Rail connections'],
                  ['stations', 'Stations'],
                  ['trains', 'Train markers'],
                ] as const
              ).map(([key, label]) => (
                <label key={key} className="rv-toggle">
                  {label}
                  <input type="checkbox" className="form-check-input m-0" checked={layers[key]} onChange={() => toggleLayer(key)} />
                </label>
              ))}
            </div>
          )}
        </div>
      </div>

      <div className="rv-radar-legend rv-glass" aria-label="Legend">
        <div className="fw-semibold mb-1 text-body">Train position source</div>
        {(['reported', 'estimated', 'scheduled'] as const).map((type) => (
          <div key={type} className="text-muted-rv">
            <span className="rv-legend-dot" style={{ background: LOCATION_COLORS[type] }} />
            {type === 'reported' ? 'Reported by provider' : type === 'estimated' ? 'Estimated from delay' : 'Timetable projection'}
          </div>
        ))}
        <div className="text-faint mt-1">Lines connect consecutive timetable points.</div>
      </div>
    </section>
  );
}
