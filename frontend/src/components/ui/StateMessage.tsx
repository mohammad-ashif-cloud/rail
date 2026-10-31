import type { ReactNode } from 'react';
import { AlertTriangle, SearchX } from 'lucide-react';

interface Props {
  title: string;
  description?: ReactNode;
  tone?: 'empty' | 'error';
  icon?: ReactNode;
  action?: ReactNode;
}

export function StateMessage({ title, description, tone = 'empty', icon, action }: Props) {
  return (
    <div className="rv-state" data-tone={tone} role={tone === 'error' ? 'alert' : 'status'}>
      <div className="rv-state-icon" aria-hidden>
        {icon ?? (tone === 'error' ? <AlertTriangle size={22} /> : <SearchX size={22} />)}
      </div>
      <h2 className="h6 text-body mb-1">{title}</h2>
      {description && <p className="mb-0 small mx-auto" style={{ maxWidth: 460 }}>{description}</p>}
      {action && <div className="mt-3">{action}</div>}
    </div>
  );
}
