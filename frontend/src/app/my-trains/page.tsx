import type { Metadata } from 'next';
import { MyTrains } from '@/components/account/MyTrains';
import { PageHeader } from '@/components/ui/PageHeader';

export const metadata: Metadata = {
  title: 'My trains & alerts',
  robots: { index: false, follow: false },
};

export default function MyTrainsPage() {
  return (
    <div className="container-xxl pb-5">
      <PageHeader eyebrow="Account" title="My trains & alerts" description="Save trains you travel on and set alerts for delays or arrivals." />
      <MyTrains />
    </div>
  );
}
