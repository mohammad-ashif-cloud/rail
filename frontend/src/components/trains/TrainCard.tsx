import Link from 'next/link';
import { ArrowRight } from 'lucide-react';
import type { Train } from '@/lib/api/types';
import { formatDuration } from '@/lib/format';

export function TrainCard({ train }: { train: Train }) {
  return (
    <Link href={`/trains/${train.train_number}`} className="rv-card rv-card-tight rv-card-link">
      <div className="d-flex align-items-center gap-3">
        <div className="rv-mono text-info fw-semibold" style={{ minWidth: 56 }}>
          {train.train_number}
        </div>
        <div className="flex-grow-1 min-w-0">
          <div className="fw-semibold text-truncate">{train.name}</div>
          <div className="small text-muted-rv d-flex flex-wrap gap-2 align-items-center">
            <span>{train.source?.name ?? '—'}</span>
            <ArrowRight size={12} aria-hidden />
            <span>{train.destination?.name ?? '—'}</span>
          </div>
        </div>
        <div className="d-none d-sm-flex flex-column align-items-end small text-muted-rv">
          {train.train_type && <span className="rv-chip">{train.train_type}</span>}
          <span className="rv-mono mt-1">
            {train.departure_time ?? '—'} · {formatDuration(train.duration_minutes)}
          </span>
        </div>
      </div>
    </Link>
  );
}
