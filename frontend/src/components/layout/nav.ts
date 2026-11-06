import { Info, Navigation, Radar, RadioTower, Route, Ticket, TrainFront, TriangleAlert, Warehouse, type LucideIcon } from 'lucide-react';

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
  { href: '/disruptions', label: 'Disruptions', icon: TriangleAlert },
  { href: '/pnr', label: 'PNR', icon: Ticket },
  { href: '/onboard', label: 'On-board', icon: Navigation },
  { href: '/cell-towers', label: 'Cell towers', icon: RadioTower },
  { href: '/about', label: 'About', icon: Info },
];

export function isActive(pathname: string, href: string): boolean {
  return href === '/' ? pathname === '/' : pathname === href || pathname.startsWith(`${href}/`);
}
