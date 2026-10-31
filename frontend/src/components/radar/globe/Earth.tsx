'use client';

import { useMemo } from 'react';
import * as THREE from 'three';
import { GLOBE_RADIUS } from '@/lib/geo';

/** Procedural night ocean with a faint graticule; no external textures to download. */
const earthVertex = /* glsl */ `
  varying vec3 vNormalW;
  varying vec3 vPos;
  varying vec3 vViewDir;
  void main() {
    vPos = position;
    vec4 world = modelMatrix * vec4(position, 1.0);
    vNormalW = normalize(mat3(modelMatrix) * normal);
    vViewDir = normalize(cameraPosition - world.xyz);
    gl_Position = projectionMatrix * viewMatrix * world;
  }
`;

const earthFragment = /* glsl */ `
  varying vec3 vNormalW;
  varying vec3 vPos;
  varying vec3 vViewDir;
  uniform vec3 uDeep;
  uniform vec3 uShallow;
  uniform vec3 uGrid;

  float gridLine(float value, float spacing, float width) {
    float d = abs(fract(value / spacing + 0.5) - 0.5) * spacing;
    float aa = fwidth(value) * 1.2;
    return 1.0 - smoothstep(width, width + aa, d);
  }

  void main() {
    vec3 p = normalize(vPos);
    float lat = degrees(asin(p.y));
    float lng = degrees(atan(p.z, -p.x));
    float grid = max(gridLine(lat, 10.0, 0.05), gridLine(lng, 10.0, 0.05)) * 0.55;

    float facing = clamp(dot(vNormalW, vViewDir), 0.0, 1.0);
    vec3 base = mix(uDeep, uShallow, pow(facing, 1.6));
    float rim = pow(1.0 - facing, 3.0);
    vec3 color = base + uGrid * grid * facing + vec3(0.12, 0.42, 0.85) * rim * 0.55;
    gl_FragColor = vec4(color, 1.0);
  }
`;

const atmosphereFragment = /* glsl */ `
  varying vec3 vNormalW;
  varying vec3 vViewDir;
  void main() {
    float intensity = pow(clamp(0.72 - dot(vNormalW, vViewDir), 0.0, 1.0), 4.0);
    gl_FragColor = vec4(0.22, 0.58, 1.0, 1.0) * intensity * 0.9;
  }
`;

export function Earth() {
  const earthMaterial = useMemo(
    () =>
      new THREE.ShaderMaterial({
        vertexShader: earthVertex,
        fragmentShader: earthFragment,
        uniforms: {
          uDeep: { value: new THREE.Color('#030915') },
          uShallow: { value: new THREE.Color('#0b2140') },
          uGrid: { value: new THREE.Color('#1d3a63') },
        },
      }),
    [],
  );

  const atmosphereMaterial = useMemo(
    () =>
      new THREE.ShaderMaterial({
        vertexShader: earthVertex,
        fragmentShader: atmosphereFragment,
        side: THREE.BackSide,
        blending: THREE.AdditiveBlending,
        transparent: true,
        depthWrite: false,
      }),
    [],
  );

  return (
    <group>
      <mesh material={earthMaterial} renderOrder={0}>
        <sphereGeometry args={[GLOBE_RADIUS, 96, 96]} />
      </mesh>
      <mesh material={atmosphereMaterial} scale={1.07}>
        <sphereGeometry args={[GLOBE_RADIUS, 64, 64]} />
      </mesh>
    </group>
  );
}
