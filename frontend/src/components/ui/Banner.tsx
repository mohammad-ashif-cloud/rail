import type { ReactNode } from 'react';
import { FlaskConical, Info, TriangleAlert } from 'lucide-react';

const ICONS = { demo: FlaskConical, info: Info, warn: TriangleAlert };

export function Banner({ tone = 'info', children }: { tone?: 'demo' | 'info' | 'warn'; children: ReactNode }) {
  const Icon = ICONS[tone];
  return (
    <div className="rv-banner" data-tone={tone}>
      <Icon size={16} className="flex-shrink-0 mt-1" aria-hidden />
      <div>{children}</div>
    </div>
  );
}
