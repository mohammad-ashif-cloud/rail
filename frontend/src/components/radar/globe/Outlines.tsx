'use client';

import { useMemo } from 'react';
import * as THREE from 'three';
import { latLngToVector } from '@/lib/geo';

export interface OutlineData {
  /** Flat [lng, lat, lng, lat, ...] rings. */
  rings: number[][];
}

function ringsToSegments(rings: number[][], radius: number): THREE.BufferGeometry {
  const positions: number[] = [];
  for (const ring of rings) {
    for (let i = 0; i + 3 < ring.length; i += 2) {
      positions.push(...latLngToVector(ring[i + 1], ring[i], radius), ...latLngToVector(ring[i + 3], ring[i + 2], radius));
    }
  }
  const geometry = new THREE.BufferGeometry();
  geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
  return geometry;
}

export function Outline({ data, radius, color, opacity }: { data: OutlineData; radius: number; color: string; opacity: number }) {
  const geometry = useMemo(() => ringsToSegments(data.rings, radius), [data, radius]);
  return (
    <lineSegments geometry={geometry} renderOrder={1}>
      <lineBasicMaterial color={color} transparent opacity={opacity} depthWrite={false} />
    </lineSegments>
  );
}
