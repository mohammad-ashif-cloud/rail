export function Skeleton({ height = 16, width = '100%', className = '' }: { height?: number; width?: number | string; className?: string }) {
  return <div className={`rv-skeleton ${className}`} style={{ height, width }} aria-hidden />;
}

export function ListSkeleton({ rows = 5 }: { rows?: number }) {
  return (
    <div className="d-flex flex-column gap-2" role="status" aria-label="Loading">
      {Array.from({ length: rows }, (_, i) => (
        <div key={i} className="rv-card rv-card-tight">
          <Skeleton height={14} width="40%" className="mb-2" />
          <Skeleton height={12} width="70%" />
        </div>
      ))}
    </div>
  );
}
