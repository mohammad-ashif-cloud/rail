import type { AnchorHTMLAttributes } from 'react';

/** Stand-in for next/link in the app bundle (see vite.config.ts). */
export default function Link({ href, ...rest }: AnchorHTMLAttributes<HTMLAnchorElement> & { href: string }) {
  return <a href={href} {...rest} />;
}
