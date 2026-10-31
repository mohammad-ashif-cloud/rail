import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { DemoBadge, FreshnessBadge, LocationBadge } from './Badges';
import { StateMessage } from './StateMessage';

describe('data classification badges', () => {
  it('labels timetable positions so they cannot be mistaken for live data', () => {
    render(<LocationBadge type="scheduled" />);
    const badge = screen.getByText('Timetable');
    expect(badge).toHaveAttribute('data-type', 'scheduled');
    expect(badge.getAttribute('title')).toMatch(/not live/i);
  });

  it('describes estimates as not GPS', () => {
    render(<LocationBadge type="estimated" />);
    expect(screen.getByText('Estimated').getAttribute('title')).toMatch(/not a gps position/i);
  });

  it('shows freshness with age', () => {
    render(<FreshnessBadge freshness={{ state: 'stale', age_seconds: 900 }} />);
    expect(screen.getByText('Stale · 15 min ago')).toHaveAttribute('data-type', 'stale');
  });

  it('shows timetable freshness without an age', () => {
    render(<FreshnessBadge freshness={{ state: 'not_applicable', age_seconds: null }} />);
    expect(screen.getByText('Timetable')).toBeInTheDocument();
  });

  it('renders a demo marker', () => {
    render(<DemoBadge />);
    expect(screen.getByText('DEMO')).toHaveAttribute('data-type', 'demo');
  });
});

describe('StateMessage', () => {
  it('uses an alert role for errors and a status role for empty states', () => {
    const { rerender } = render(<StateMessage tone="error" title="Broken" description="API down" />);
    expect(screen.getByRole('alert')).toHaveTextContent('Broken');
    rerender(<StateMessage title="Nothing here" />);
    expect(screen.getByRole('status')).toHaveTextContent('Nothing here');
  });
});
