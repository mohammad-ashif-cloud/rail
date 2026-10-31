import type { ReactNode } from 'react';

export function PageHeader({ eyebrow, title, description, children }: { eyebrow?: string; title: ReactNode; description?: ReactNode; children?: ReactNode }) {
  return (
    <header className="rv-page-header">
      {eyebrow && <div className="rv-eyebrow">{eyebrow}</div>}
      <h1 className="h2 mb-2">{title}</h1>
      {description && <p className="text-muted-rv mb-0" style={{ maxWidth: 680 }}>{description}</p>}
      {children && <div className="mt-4">{children}</div>}
    </header>
  );
}
