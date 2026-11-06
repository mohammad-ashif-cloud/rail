/** Top of the dial: faster than any Indian passenger train runs today. */
const MAX_KMH = 180;
const TICKS = [0, 20, 40, 60, 80, 100, 120, 140, 160, 180];
const CX = 100;
const CY = 100;
const R = 80;

/** Point on the dial for a speed: 0 at the left, MAX_KMH at the right, over the top half-circle. */
function point(kmh: number, radius: number): [number, number] {
  const angle = Math.PI * (1 - Math.min(MAX_KMH, Math.max(0, kmh)) / MAX_KMH);
  return [CX + radius * Math.cos(angle), CY - radius * Math.sin(angle)];
}

/**
 * Speed measured by this phone's GPS on a half-circle dial. It is the passenger's own measurement, never a speed
 * reported by the railway; null (no fix yet, or not enough movement) shows "—" and no needle.
 */
export function Speedometer({ kmh }: { kmh: number | null }) {
  const [sx, sy] = point(0, R);
  const [ex, ey] = point(MAX_KMH, R);
  const value = kmh === null ? null : Math.round(kmh);
  const [vx, vy] = point(value ?? 0, R);
  const [nx, ny] = point(value ?? 0, R - 18);
  return (
    <figure className="rv-speedo mb-0" aria-label={value === null ? 'Speed not measured yet' : `Speed ${value} km/h, measured by your phone's GPS`}>
      <svg viewBox="0 0 200 118" role="img" aria-hidden>
        <path className="rv-speedo-track" d={`M ${sx} ${sy} A ${R} ${R} 0 0 1 ${ex} ${ey}`} />
        {value !== null && value > 0 && <path className="rv-speedo-value" d={`M ${sx} ${sy} A ${R} ${R} 0 0 1 ${vx} ${vy}`} />}
        {TICKS.map((t) => {
          const [ax, ay] = point(t, R - 11);
          const [bx, by] = point(t, R - 5);
          const [lx, ly] = point(t, R - 22);
          return (
            <g key={t}>
              <line className="rv-speedo-tick" x1={ax} y1={ay} x2={bx} y2={by} />
              {t % 40 === 0 && (
                <text className="rv-speedo-label" x={lx} y={ly + 3} textAnchor="middle">
                  {t}
                </text>
              )}
            </g>
          );
        })}
        {value !== null && <line className="rv-speedo-needle" x1={CX} y1={CY} x2={nx} y2={ny} />}
        <circle className="rv-speedo-hub" cx={CX} cy={CY} r={5} />
      </svg>
      <figcaption>
        <span className="rv-speedo-number rv-mono">{value ?? '—'}</span> <span className="small text-muted-rv">km/h</span>
        <span className="d-block small text-faint">measured by your phone&apos;s GPS</span>
      </figcaption>
    </figure>
  );
}
