'use client';

import { useMemo } from 'react';
import * as THREE from 'three';
import { arcPoints } from '@/lib/geo';
import type { RadarNetwork } from '@/lib/api/types';

const RADIUS = 1.0025;

/**
 * All station-to-station connections in one draw call. Brightness scales with the number of
 * scheduled services on the segment (additive blending: darker = fainter).
 */
export function NetworkLines({ network }: { network: RadarNetwork }) {
  const geometry = useMemo(() => {
    const positions: number[] = [];
    const colors: number[] = [];
    const maxLog = Math.log1p(Math.max(1, ...network.edges.map((e) => e[2])));
    const low = new THREE.Color('#123a5e');
    const high = new THREE.Color('#4cc9f0');
    const c = new THREE.Color();

    for (const [a, b, services] of network.edges) {
      const sa = network.stations[a];
      const sb = network.stations[b];
      const pts = arcPoints(sa[2], sa[3], sb[2], sb[3], RADIUS);
      c.copy(low).lerp(high, Math.log1p(services) / maxLog);
      for (let i = 0; i + 5 < pts.length; i += 3) {
        positions.push(pts[i], pts[i + 1], pts[i + 2], pts[i + 3], pts[i + 4], pts[i + 5]);
        colors.push(c.r, c.g, c.b, c.r, c.g, c.b);
      }
    }

    const g = new THREE.BufferGeometry();
    g.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    g.setAttribute('color', new THREE.Float32BufferAttribute(colors, 3));
    return g;
  }, [network]);

  return (
    <lineSegments geometry={geometry} renderOrder={2}>
      <lineBasicMaterial vertexColors transparent opacity={0.85} blending={THREE.AdditiveBlending} depthWrite={false} />
    </lineSegments>
  );
}
