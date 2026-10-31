import type { TrainStop } from '@/lib/api/types';

/** Lightweight SVG route map (equirectangular, fitted to the route), rendered on the server. */
export function RouteMap({ stops }: { stops: TrainStop[] }) {
  const points = stops.filter((s) => s.station?.latitude != null && s.station?.longitude != null);
  if (points.length < 2) {
    return <p className="small text-muted-rv mb-0">Not enough station coordinates to draw this route.</p>;
  }

  const lats = points.map((s) => s.station!.latitude!);
  const lngs = points.map((s) => s.station!.longitude!);
  const [minLat, maxLat, minLng, maxLng] = [Math.min(...lats), Math.max(...lats), Math.min(...lngs), Math.max(...lngs)];
  const width = 600;
  const height = 360;
  const pad = 28;
  const span = Math.max(maxLat - minLat, (maxLng - minLng) * Math.cos(((minLat + maxLat) / 2) * (Math.PI / 180)), 0.2);
  const scale = Math.min(width - pad * 2, height - pad * 2) / span;
  const kx = Math.cos(((minLat + maxLat) / 2) * (Math.PI / 180));
  const cx = (minLng + maxLng) / 2;
  const cy = (minLat + maxLat) / 2;
  const x = (lng: number) => width / 2 + (lng - cx) * kx * scale;
  const y = (lat: number) => height / 2 - (lat - cy) * scale;

  const path = points.map((s, i) => `${i === 0 ? 'M' : 'L'}${x(s.station!.longitude!).toFixed(1)},${y(s.station!.latitude!).toFixed(1)}`).join(' ');
  const halts = points.filter((s) => s.is_halt);
  const first = points[0];
  const last = points[points.length - 1];

  return (
    <svg viewBox={`0 0 ${width} ${height}`} className="rv-route-map" role="img" aria-label={`Route map from ${first.station!.name} to ${last.station!.name}`}>
      <rect width={width} height={height} rx="12" fill="#07101f" />
      <path d={path} fill="none" stroke="#4cc9f0" strokeWidth="2.2" strokeLinejoin="round" strokeLinecap="round" opacity="0.9" />
      {halts.map((s) => (
        <circle key={s.sequence} cx={x(s.station!.longitude!)} cy={y(s.station!.latitude!)} r="3" fill="#e7edf7">
          <title>{`${s.station!.name} (${s.station!.code})`}</title>
        </circle>
      ))}
      {[first, last].map((s, i) => (
        <g key={s.sequence}>
          <circle cx={x(s.station!.longitude!)} cy={y(s.station!.latitude!)} r="6" fill={i === 0 ? '#34d399' : '#fbbf24'} />
          <text
            x={x(s.station!.longitude!) + 10}
            y={y(s.station!.latitude!) + 4}
            fill="#e7edf7"
            fontSize="13"
            fontFamily="var(--rv-font-body)"
          >
            {s.station!.code}
          </text>
        </g>
      ))}
    </svg>
  );
}
