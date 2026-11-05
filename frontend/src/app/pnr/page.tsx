import type { Metadata } from 'next';
import { PnrLookup } from '@/components/pnr/PnrLookup';
import { PageHeader } from '@/components/ui/PageHeader';

export const metadata: Metadata = {
  title: 'PNR status',
  description: 'Check the booking status of an Indian Railways PNR.',
  alternates: { canonical: '/pnr' },
  // Personal lookups: nothing here to index.
  robots: { index: false },
};

export default function PnrPage() {
  return (
    <div className="container-xxl pb-5">
      <PageHeader
        eyebrow="PNR"
        title="PNR status"
        description="Booking and current status for each passenger, from Indian Railways via RailRadar."
      />
      <PnrLookup />
    </div>
  );
}
