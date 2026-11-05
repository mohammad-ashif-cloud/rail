'use client';

import { useEffect, useRef } from 'react';
import type { RadarNetwork, RadarTrain } from '@/lib/api/types';
import type { OutlineData } from './globe/Outlines';
import { CATEGORY_STYLES, LOCATION_COLORS, categoryOf } from '@/lib/trains/categories';

const BOUNDS = { minLng: 67, maxLng: 98, minLat: 6, maxLat: 37.5 };

/** 2D canvas rendering used when WebGL is unavailable. */
export function FallbackMap({ network, india, trains }: { network: RadarNetwork | null; india: OutlineData | null; trains: RadarTrain[] }) {
  const ref = useRef<HTMLCanvasElement>(null);

  useEffect(() => {
    const canvas = ref.current;
    if (!canvas) return;
    const draw = () => {
      const dpr = window.devicePixelRatio || 1;
      const { width, height } = canvas.getBoundingClientRect();
      canvas.width = width * dpr;
      canvas.height = height * dpr;
      const ctx = canvas.getContext('2d');
      if (!ctx) return;
      ctx.scale(dpr, dpr);
      const scale = Math.min(width / (BOUNDS.maxLng - BOUNDS.minLng), height / (BOUNDS.maxLat - BOUNDS.minLat));
      const ox = (width - (BOUNDS.maxLng - BOUNDS.minLng) * scale) / 2;
      const oy = (height - (BOUNDS.maxLat - BOUNDS.minLat) * scale) / 2;
      const x = (lng: number) => ox + (lng - BOUNDS.minLng) * scale;
      const y = (lat: number) => oy + (BOUNDS.maxLat - lat) * scale;

      ctx.clearRect(0, 0, width, height);
      ctx.strokeStyle = 'rgba(125, 211, 252, 0.7)';
      ctx.lineWidth = 1;
      for (const ring of india?.rings ?? []) {
        ctx.beginPath();
        for (let i = 0; i < ring.length; i += 2) (i === 0 ? ctx.moveTo : ctx.lineTo).call(ctx, x(ring[i]), y(ring[i + 1]));
        ctx.stroke();
      }
      if (network) {
        ctx.strokeStyle = 'rgba(76, 201, 240, 0.22)';
        ctx.beginPath();
        for (const [a, b] of network.edges) {
          const sa = network.stations[a];
          const sb = network.stations[b];
          ctx.moveTo(x(sa[3]), y(sa[2]));
          ctx.lineTo(x(sb[3]), y(sb[2]));
        }
        ctx.stroke();
      }
      // Fill = train category, ring = location classification (the same split as the map markers).
      ctx.lineWidth = 1.5;
      for (const t of trains) {
        ctx.fillStyle = CATEGORY_STYLES[categoryOf(t)].color;
        ctx.strokeStyle = LOCATION_COLORS[t.location_type];
        ctx.beginPath();
        ctx.arc(x(t.longitude), y(t.latitude), 3, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
      }
    };
    draw();
    window.addEventListener('resize', draw);
    return () => window.removeEventListener('resize', draw);
  }, [network, india, trains]);

  return <canvas ref={ref} className="w-100 h-100" role="img" aria-label="2D map of India's railway network (WebGL unavailable)" />;
}

let webglSupport: boolean | undefined;

/** Feature-detects WebGL once per page load (creating contexts is not free). */
export function hasWebGL(): boolean {
  if (webglSupport === undefined) {
    try {
      const canvas = document.createElement('canvas');
      webglSupport = Boolean(canvas.getContext('webgl2') ?? canvas.getContext('webgl'));
    } catch {
      webglSupport = false;
    }
  }
  return webglSupport;
}
