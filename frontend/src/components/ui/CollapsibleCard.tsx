'use client';

import { useCallback, useState, type ReactNode } from 'react';
import { ChevronDown } from 'lucide-react';

/**
 * Collapsible cards on phones (the On-board look): the card title becomes a toggle and a collapsed card shows only its
 * header row (`.rv-card-head`). Larger screens always show the whole card (globals.css, "Collapsible cards").
 * The default state is rendered on the server, so a card that starts collapsed never flashes open.
 */
export function useCardCollapse(defaultOpen = true) {
  const [open, setOpen] = useState(defaultOpen);
  const toggle = useCallback(() => setOpen((o) => !o), []);
  return { open, toggle, cardProps: { 'data-collapsed': !open } as const };
}

export function CardTitle({
  open,
  onToggle,
  className = 'h5 mb-0',
  head = false,
  children,
}: {
  open: boolean;
  onToggle: () => void;
  className?: string;
  /** The title is the card's whole header row (no wrapper with buttons next to it). */
  head?: boolean;
  children: ReactNode;
}) {
  return (
    <h2 className={`${className}${head ? ' rv-card-head' : ''}`}>
      <button type="button" className="rv-card-toggle" aria-expanded={open} onClick={onToggle}>
        {children}
        <ChevronDown size={18} className="rv-card-chevron" aria-hidden />
      </button>
    </h2>
  );
}
