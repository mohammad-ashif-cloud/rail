import type { Metadata } from 'next';
import { PageHeader } from '@/components/ui/PageHeader';
import { CellExplorer } from '@/components/cells/CellExplorer';

export const metadata: Metadata = {
  title: 'Cell towers',
  description: 'Estimated mobile network cell locations around Delhi/NCR from a community-maintained database, with search and nearby lookup.',
  alternates: { canonical: '/cell-towers' },
};

export default function CellTowersPage() {
  return (
    <div className="container-xxl pb-5">
      <PageHeader
        eyebrow="Cellular network"
        title="Cell towers"
        description="Estimated mobile network cell locations around Delhi/NCR (pilot area), from a community-maintained database. These are static records: they do not show live connections or train positions."
      />
      <CellExplorer />
    </div>
  );
}
