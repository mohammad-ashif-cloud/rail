import Link from 'next/link';
import { NAV_ITEMS } from './nav';

export function SiteFooter() {
  return (
    <footer className="rv-footer">
      <div className="container-xxl d-flex flex-column flex-md-row gap-3 justify-content-between">
        <div style={{ maxWidth: 520 }}>
          <div className="text-muted-rv fw-semibold mb-1">RailVerse 3D</div>
          <p className="mb-0">
            Independent project, not affiliated with Indian Railways, CRIS, NTES or IRCTC. Timetable data comes from the
            CC0 datameet open dataset (about 2016) and may be outdated. Positions are always labelled by source.
          </p>
        </div>
        <nav aria-label="Footer" className="d-flex flex-wrap gap-3 align-items-start">
          {NAV_ITEMS.map((item) => (
            <Link key={item.href} href={item.href}>
              {item.label}
            </Link>
          ))}
          <Link href="/my-trains">My trains</Link>
        </nav>
      </div>
    </footer>
  );
}
