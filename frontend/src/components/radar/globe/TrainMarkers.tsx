'use client';

import { useEffect, useMemo, useRef } from 'react';
import type { ThreeEvent } from '@react-three/fiber';
import * as THREE from 'three';
import { latLngToVector } from '@/lib/geo';
import type { RadarTrain } from '@/lib/api/types';
import { CATEGORY_STYLES, LOCATION_COLORS, categoryOf } from '@/lib/trains/categories';
import { useRadarStore } from '@/store/radarStore';

const RADIUS = 1.006;
const Z_AXIS = new THREE.Vector3(0, 0, 1);

/** Kept for existing imports; the definition lives in the central category config. */
export { LOCATION_COLORS };

/**
 * Two instanced meshes for every train marker: the sphere is coloured by train category, the ring
 * around it by location classification, so neither dimension replaces the other.
 */
export function TrainMarkers({ trains }: { trains: RadarTrain[] }) {
  const ref = useRef<THREE.InstancedMesh>(null);
  const ringRef = useRef<THREE.InstancedMesh>(null);
  const selectedTrain = useRadarStore((s) => s.selectedTrain);
  const selectTrain = useRadarStore((s) => s.selectTrain);
  const setHover = useRadarStore((s) => s.setHover);
  const focusOn = useRadarStore((s) => s.focusOn);
  const capacity = Math.max(1, trains.length);

  const geometry = useMemo(() => new THREE.SphereGeometry(0.0038, 10, 10), []);
  const ringGeometry = useMemo(() => new THREE.RingGeometry(0.0048, 0.0066, 20), []);

  useEffect(() => {
    const mesh = ref.current;
    const rings = ringRef.current;
    if (!mesh || !rings) return;
    const matrix = new THREE.Matrix4();
    const color = new THREE.Color();
    const position = new THREE.Vector3();
    const facing = new THREE.Quaternion();
    const scale = new THREE.Vector3();
    trains.forEach((t, i) => {
      position.set(...latLngToVector(t.latitude, t.longitude, RADIUS));
      const s = t.train_number === selectedTrain ? 2.2 : 1;
      scale.set(s, s, s);
      matrix.makeScale(s, s, s).setPosition(position);
      mesh.setMatrixAt(i, matrix);
      mesh.setColorAt(i, color.set(CATEGORY_STYLES[categoryOf(t)].color));
      // The ring lies flat on the globe surface, facing outwards.
      facing.setFromUnitVectors(Z_AXIS, position.clone().normalize());
      rings.setMatrixAt(i, matrix.compose(position, facing, scale));
      rings.setColorAt(i, color.set(LOCATION_COLORS[t.location_type]));
    });
    for (const m of [mesh, rings]) {
      m.count = trains.length;
      m.instanceMatrix.needsUpdate = true;
      if (m.instanceColor) m.instanceColor.needsUpdate = true;
      m.computeBoundingSphere();
    }
  }, [trains, selectedTrain]);

  const train = (e: ThreeEvent<PointerEvent | MouseEvent>) => (e.instanceId !== undefined ? trains[e.instanceId] : undefined);

  return (
    <group>
      <instancedMesh key={`ring-${capacity}`} ref={ringRef} args={[ringGeometry, undefined, capacity]} renderOrder={4} raycast={() => null}>
        <meshBasicMaterial toneMapped={false} side={THREE.DoubleSide} />
      </instancedMesh>
      <instancedMesh
        key={capacity}
        ref={ref}
        args={[geometry, undefined, capacity]}
        renderOrder={5}
        onPointerMove={(e) => {
          const t = train(e);
          if (!t) return;
          e.stopPropagation();
          setHover({
            kind: 'train',
            id: t.train_number,
            label: `${t.train_number} ${t.name}${t.is_demo ? ' · DEMO' : ''}`,
            position: latLngToVector(t.latitude, t.longitude, RADIUS),
            train: { number: t.train_number, name: t.name, category: categoryOf(t), location: t.location_type, demo: t.is_demo },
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
    </group>
  );
}
