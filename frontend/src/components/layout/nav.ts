import { Info, Radar, Route, TrainFront, Warehouse, type LucideIcon } from 'lucide-react';

export interface NavItem {
  href: string;
  label: string;
  icon: LucideIcon;
}

export const NAV_ITEMS: NavItem[] = [
  { href: '/', label: 'Live Radar', icon: Radar },
  { href: '/trains', label: 'Trains', icon: TrainFront },
  { href: '/stations', label: 'Stations', icon: Warehouse },
  { href: '/routes', label: 'Routes', icon: Route },
  { href: '/about', label: 'About', icon: Info },
];

export function isActive(pathname: string, href: string): boolean {
  return href === '/' ? pathname === '/' : pathname === href || pathname.startsWith(`${href}/`);
}
