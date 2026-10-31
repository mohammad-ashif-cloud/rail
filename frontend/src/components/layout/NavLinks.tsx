'use client';

import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { useState } from 'react';
import { Menu, UserRound, X } from 'lucide-react';
import { GlobalSearch } from './GlobalSearch';
import { NAV_ITEMS, isActive } from './nav';

export function NavLinks({ pathname, withAccount = false }: { pathname: string; withAccount?: boolean }) {
  return (
    <>
      {NAV_ITEMS.map(({ href, label, icon: Icon }) => (
        <Link key={href} href={href} className="rv-nav-link" aria-current={isActive(pathname, href) ? 'page' : undefined}>
          <Icon size={16} aria-hidden />
          {label}
        </Link>
      ))}
      {withAccount && (
        <Link href="/my-trains" className="rv-nav-link" aria-current={isActive(pathname, '/my-trains') ? 'page' : undefined}>
          <UserRound size={16} aria-hidden />
          My trains & alerts
        </Link>
      )}
    </>
  );
}

export function DesktopNav() {
  return <NavLinks pathname={usePathname()} />;
}

export function MobileMenu() {
  const pathname = usePathname();
  // The menu belongs to the page it was opened on, so it closes itself on navigation.
  const [openOn, setOpenOn] = useState<string | null>(null);
  const open = openOn === pathname;

  return (
    <>
      <button
        type="button"
        className="rv-icon-btn d-lg-none ms-auto ms-md-0"
        aria-expanded={open}
        aria-controls="rv-mobile-nav"
        aria-label={open ? 'Close menu' : 'Open menu'}
        onClick={() => setOpenOn(open ? null : pathname)}
      >
        {open ? <X size={18} /> : <Menu size={18} />}
      </button>
      {open && (
        <div id="rv-mobile-nav" className="rv-mobile-nav d-lg-none">
          <div className="d-md-none mb-3">
            <GlobalSearch />
          </div>
          <nav className="d-flex flex-column gap-1" aria-label="Main">
            <NavLinks pathname={pathname} withAccount />
          </nav>
        </div>
      )}
    </>
  );
}
