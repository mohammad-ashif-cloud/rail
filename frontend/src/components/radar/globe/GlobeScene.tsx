'use client';

import { useState } from 'react';
import { Canvas } from '@react-three/fiber';
import { Html, OrbitControls, Stars } from '@react-three/drei';
import { homeView, latLngToVector } from '@/lib/geo';
import type { RadarNetwork, RadarTrain } from '@/lib/api/types';
import { useRadarStore } from '@/store/radarStore';
import { TrainTooltip } from '../TrainTooltip';
import { CameraRig } from './CameraRig';
import { Earth } from './Earth';
import { NetworkLines } from './NetworkLines';
import { Outline, type OutlineData } from './Outlines';
import { RouteHighlight } from './RouteHighlight';
import { StationPoints } from './StationPoints';
import { TrainMarkers } from './TrainMarkers';

export interface GlobeSceneProps {
  land: OutlineData | null;
  india: OutlineData | null;
  network: RadarNetwork | null;
  trains: RadarTrain[];
  route: [number, number][] | null;
}

function initialCamera(): [number, number, number] {
  const view = homeView(window.innerWidth);
  return latLngToVector(view.lat, view.lng, view.distance);
}

function HoverLabel() {
  const hover = useRadarStore((s) => s.hover);
  if (!hover) return null;
  return (
    <Html position={hover.position} zIndexRange={[10, 0]} style={{ pointerEvents: 'none' }}>
      <div className="rv-radar-tooltip">{hover.train ? <TrainTooltip {...hover.train} /> : hover.label}</div>
    </Html>
  );
}

export default function GlobeScene({ land, india, network, trains, route }: GlobeSceneProps) {
  const layers = useRadarStore((s) => s.layers);
  const clearSelection = useRadarStore((s) => s.selectStation);
  // Computed once: the camera's starting point must not reset on re-render.
  const [cameraStart] = useState(initialCamera);

  return (
    <Canvas
      frameloop="demand"
      dpr={[1, 2]}
      camera={{ position: cameraStart, fov: 40, near: 0.01, far: 100 }}
      gl={{ antialias: true, powerPreference: 'high-performance' }}
      raycaster={{ params: { Points: { threshold: 0.005 }, Line: { threshold: 0 }, Mesh: {}, LOD: {}, Sprite: {} } }}
      onPointerMissed={() => clearSelection(null)}
      aria-label="Interactive 3D globe of India's railway network"
    >
      <color attach="background" args={['#050a16']} />
      <Stars radius={60} depth={30} count={2500} factor={2.2} saturation={0} fade speed={0} />
      <Earth />
      {land && <Outline data={land} radius={1.0008} color="#2e5b8a" opacity={0.55} />}
      {india && <Outline data={india} radius={1.0015} color="#7dd3fc" opacity={0.9} />}
      {network && layers.network && <NetworkLines network={network} />}
      {network && layers.stations && <StationPoints network={network} />}
      {route && <RouteHighlight coordinates={route} />}
      {layers.trains && trains.length > 0 && <TrainMarkers trains={trains} />}
      <HoverLabel />
      <CameraRig />
      <OrbitControls
        makeDefault
        enablePan={false}
        enableDamping
        dampingFactor={0.08}
        rotateSpeed={0.45}
        zoomSpeed={0.7}
        minDistance={1.12}
        maxDistance={4.5}
      />
    </Canvas>
  );
}
