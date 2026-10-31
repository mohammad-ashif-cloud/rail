'use client';

import { useMemo, useRef } from 'react';
import { useFrame, useThree, type ThreeEvent } from '@react-three/fiber';
import * as THREE from 'three';
import { latLngToVector } from '@/lib/geo';
import type { RadarNetwork } from '@/lib/api/types';
import { useRadarStore } from '@/store/radarStore';

const RADIUS = 1.003;

const vertex = /* glsl */ `
  attribute float aTraffic;
  uniform float uMinTraffic;
  uniform float uPixelRatio;
  varying float vVisible;
  varying float vTraffic;
  void main() {
    vVisible = aTraffic >= uMinTraffic ? 1.0 : 0.0;
    vTraffic = aTraffic;
    vec4 mv = modelViewMatrix * vec4(position, 1.0);
    float size = (1.6 + log(1.0 + aTraffic) * 0.75) * uPixelRatio;
    gl_PointSize = vVisible * size * clamp(2.4 / -mv.z, 0.6, 3.0);
    gl_Position = projectionMatrix * mv;
  }
`;

const fragment = /* glsl */ `
  varying float vVisible;
  varying float vTraffic;
  void main() {
    if (vVisible < 0.5) discard;
    vec2 c = gl_PointCoord - 0.5;
    float d = length(c);
    if (d > 0.5) discard;
    float alpha = smoothstep(0.5, 0.2, d);
    vec3 color = mix(vec3(0.45, 0.78, 0.95), vec3(0.92, 0.98, 1.0), clamp(log(1.0 + vTraffic) / 6.0, 0.0, 1.0));
    gl_FragColor = vec4(color, alpha * 0.95);
  }
`;

/**
 * All stations as one THREE.Points draw call. Level of detail: minor stations are hidden
 * until the camera zooms in (uMinTraffic is driven by camera distance).
 */
export function StationPoints({ network }: { network: RadarNetwork }) {
  const selectStation = useRadarStore((s) => s.selectStation);
  const setHover = useRadarStore((s) => s.setHover);
  const focusOn = useRadarStore((s) => s.focusOn);
  const { camera, gl } = useThree();
  const minTraffic = useRef(0);
  const pointsRef = useRef<THREE.Points>(null);

  const { geometry, material } = useMemo(() => {
    const positions = new Float32Array(network.stations.length * 3);
    const traffic = new Float32Array(network.stations.length);
    network.stations.forEach(([, , lat, lng], i) => {
      positions.set(latLngToVector(lat, lng, RADIUS), i * 3);
      traffic[i] = network.station_traffic[i] ?? 0;
    });
    const g = new THREE.BufferGeometry();
    g.setAttribute('position', new THREE.BufferAttribute(positions, 3));
    g.setAttribute('aTraffic', new THREE.BufferAttribute(traffic, 1));
    g.computeBoundingSphere();
    const m = new THREE.ShaderMaterial({
      vertexShader: vertex,
      fragmentShader: fragment,
      transparent: true,
      depthWrite: false,
      uniforms: { uMinTraffic: { value: 0 }, uPixelRatio: { value: 1 } },
    });
    return { geometry: g, material: m };
  }, [network]);

  useFrame(({ camera: cam }) => {
    const points = pointsRef.current;
    if (!points) return;
    const distance = cam.position.length();
    // Far away: only junctions with many services. Close up: every station.
    const next = distance > 2.6 ? 40 : distance > 2.0 ? 15 : distance > 1.5 ? 4 : 0;
    minTraffic.current = next;
    const uniforms = (points.material as THREE.ShaderMaterial).uniforms;
    uniforms.uMinTraffic.value = next;
    uniforms.uPixelRatio.value = gl.getPixelRatio();
  });

  const pick = (e: ThreeEvent<PointerEvent | MouseEvent>) => {
    // The raycaster returns hits sorted by distance; take the first visible, front-facing one.
    for (const hit of e.intersections) {
      if (hit.object !== e.eventObject || hit.index === undefined) continue;
      if ((network.station_traffic[hit.index] ?? 0) < minTraffic.current) continue;
      if (hit.point.dot(camera.position) <= 0) continue;
      return hit.index;
    }
    return null;
  };

  return (
    <points
      ref={pointsRef}
      geometry={geometry}
      material={material}
      renderOrder={3}
      onPointerMove={(e) => {
        const index = pick(e);
        if (index === null) return;
        e.stopPropagation();
        const [code, name] = network.stations[index];
        const p = geometry.attributes.position;
        setHover({ kind: 'station', id: code, label: `${name} (${code})`, position: [p.getX(index), p.getY(index), p.getZ(index)] });
      }}
      onPointerOut={() => setHover(null)}
      onClick={(e) => {
        const index = pick(e);
        if (index === null) return;
        e.stopPropagation();
        const [code, , lat, lng] = network.stations[index];
        selectStation(code);
        focusOn(lat, lng, Math.min(camera.position.length(), 1.8));
      }}
    />
  );
}
