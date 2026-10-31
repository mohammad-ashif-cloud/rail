'use client';

import { useEffect, useRef } from 'react';
import { useFrame, useThree } from '@react-three/fiber';
import * as THREE from 'three';
import { latLngToVector } from '@/lib/geo';
import { useRadarStore } from '@/store/radarStore';

const DURATION = 1.1;

function easeInOutCubic(t: number) {
  return t < 0.5 ? 4 * t * t * t : 1 - (-2 * t + 2) ** 3 / 2;
}

/**
 * Smoothly flies the camera to the store's focus target, interpolating direction on the
 * sphere (slerp) and distance separately so the path arcs around the globe.
 */
export function CameraRig() {
  const { camera, invalidate } = useThree();
  const focus = useRadarStore((s) => s.focus);
  const anim = useRef<{ from: THREE.Vector3; to: THREE.Vector3; fromDist: number; toDist: number; t: number } | null>(null);

  useEffect(() => {
    if (!focus) return;
    const to = new THREE.Vector3(...latLngToVector(focus.lat, focus.lng, 1)).normalize();
    anim.current = {
      from: camera.position.clone().normalize(),
      to,
      fromDist: camera.position.length(),
      toDist: focus.distance,
      t: 0,
    };
    invalidate();
  }, [focus, camera, invalidate]);

  useFrame((_, delta) => {
    const a = anim.current;
    if (!a) return;
    a.t = Math.min(1, a.t + delta / DURATION);
    const k = easeInOutCubic(a.t);
    const dir = a.from.clone().lerp(a.to, k).normalize();
    // Avoid degenerate lerp when flying to the antipode.
    if (!Number.isFinite(dir.x)) dir.copy(a.to);
    camera.position.copy(dir.multiplyScalar(a.fromDist + (a.toDist - a.fromDist) * k));
    camera.lookAt(0, 0, 0);
    if (a.t >= 1) anim.current = null;
    invalidate();
  });

  return null;
}
