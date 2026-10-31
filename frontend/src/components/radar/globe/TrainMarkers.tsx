'use client';

import { useEffect, useMemo, useRef } from 'react';
import type { ThreeEvent } from '@react-three/fiber';
import * as THREE from 'three';
import { latLngToVector } from '@/lib/geo';
import type { LocationType, RadarTrain } from '@/lib/api/types';
import { useRadarStore } from '@/store/radarStore';

const RADIUS = 1.006;

export const LOCATION_COLORS: Record<LocationType, string> = {
  reported: '#34d399',
  estimated: '#fbbf24',
  scheduled: '#a78bfa',
  unknown: '#64748b',
};

/** One instanced mesh for every train marker; colour encodes the location classification. */
export function TrainMarkers({ trains }: { trains: RadarTrain[] }) {
  const ref = useRef<THREE.InstancedMesh>(null);
  const selectedTrain = useRadarStore((s) => s.selectedTrain);
  const selectTrain = useRadarStore((s) => s.selectTrain);
  const setHover = useRadarStore((s) => s.setHover);
  const focusOn = useRadarStore((s) => s.focusOn);
  const capacity = Math.max(1, trains.length);

  const geometry = useMemo(() => new THREE.SphereGeometry(0.0042, 10, 10), []);

  useEffect(() => {
    const mesh = ref.current;
    if (!mesh) return;
    const matrix = new THREE.Matrix4();
    const color = new THREE.Color();
    trains.forEach((t, i) => {
      const [x, y, z] = latLngToVector(t.latitude, t.longitude, RADIUS);
      const scale = t.train_number === selectedTrain ? 2.2 : 1;
      matrix.makeScale(scale, scale, scale).setPosition(x, y, z);
      mesh.setMatrixAt(i, matrix);
      mesh.setColorAt(i, color.set(LOCATION_COLORS[t.location_type]));
    });
    mesh.count = trains.length;
    mesh.instanceMatrix.needsUpdate = true;
    if (mesh.instanceColor) mesh.instanceColor.needsUpdate = true;
    mesh.computeBoundingSphere();
  }, [trains, selectedTrain]);

  const train = (e: ThreeEvent<PointerEvent | MouseEvent>) => (e.instanceId !== undefined ? trains[e.instanceId] : undefined);

  return (
    <instancedMesh
      key={capacity}
      ref={ref}
      args={[geometry, undefined, capacity]}
      renderOrder={4}
      onPointerMove={(e) => {
        const t = train(e);
        if (!t) return;
        e.stopPropagation();
        setHover({
          kind: 'train',
          id: t.train_number,
          label: `${t.train_number} ${t.name}${t.is_demo ? ' · DEMO' : ''}`,
          position: latLngToVector(t.latitude, t.longitude, RADIUS),
        });
      }}
      onPointerOut={() => setHover(null)}
      onClick={(e) => {
        const t = train(e);
        if (!t) return;
        e.stopPropagation();
        selectTrain(t.train_number);
        focusOn(t.latitude, t.longitude, 1.8);
      }}
    >
      <meshBasicMaterial toneMapped={false} />
    </instancedMesh>
  );
}
