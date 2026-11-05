import Link from 'next/link';
import { Suspense } from 'react';
import { Menu, TrainTrack, UserRound } from 'lucide-react';
import { GlobalSearch } from './GlobalSearch';
import { DesktopNav, MobileMenu, NavLinks } from './NavLinks';

/** Static shell; the path-aware parts are client islands inside <Suspense>. */
export function SiteHeader() {
  return (
    <header className="rv-header">
      <div className="container-fluid h-100 d-flex align-items-center gap-3">
        <Link href="/" className="rv-brand flex-shrink-0" aria-label="RailVerse 3D home">
          <span className="rv-brand-mark" aria-hidden>
            <TrainTrack size={17} strokeWidth={2.4} />
          </span>
          <span>
            RailVerse<small>3D</small>
          </span>
        </Link>

        <nav className="d-none d-lg-flex align-items-center gap-1 ms-2" aria-label="Main">
          <Suspense fallback={<NavLinks pathname="" />}>
            <DesktopNav />
          </Suspense>
        </nav>

        <div className="ms-auto d-none d-md-block flex-grow-1" style={{ maxWidth: 360 }}>
          <GlobalSearch />
        </div>

        <Link href="/my-trains" className="rv-icon-btn d-none d-md-inline-grid ms-1" aria-label="My trains and alerts" title="My trains & alerts">
          <UserRound size={17} />
        </Link>

        <Suspense
          fallback={
            <button type="button" className="rv-icon-btn d-lg-none ms-auto ms-md-0" aria-label="Open menu" disabled>
              <Menu size={18} />
            </button>
          }
        >
          <MobileMenu />
        </Suspense>
      </div>
    </header>
  );
}
