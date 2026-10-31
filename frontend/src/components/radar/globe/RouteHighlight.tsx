'use client';

import { useMemo } from 'react';
import * as THREE from 'three';
import { arcPoints } from '@/lib/geo';

const RADIUS = 1.0045;

/** Selected train's route as a bright polyline over the network. */
export function RouteHighlight({ coordinates }: { coordinates: [number, number][] }) {
  const geometry = useMemo(() => {
    const positions: number[] = [];
    for (let i = 0; i + 1 < coordinates.length; i++) {
      const [lng1, lat1] = coordinates[i];
      const [lng2, lat2] = coordinates[i + 1];
      const pts = arcPoints(lat1, lng1, lat2, lng2, RADIUS, 60);
      for (let j = 0; j + 5 < pts.length; j += 3) {
        positions.push(pts[j], pts[j + 1], pts[j + 2], pts[j + 3], pts[j + 4], pts[j + 5]);
      }
    }
    const g = new THREE.BufferGeometry();
    g.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    return g;
  }, [coordinates]);

  return (
    <lineSegments geometry={geometry} renderOrder={5}>
      <lineBasicMaterial color="#fde68a" transparent opacity={0.95} depthWrite={false} />
    </lineSegments>
  );
}
