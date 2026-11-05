import type { Metadata } from 'next';
import { OnboardApp } from '@/components/onboard/OnboardApp';
import { PageHeader } from '@/components/ui/PageHeader';

export const metadata: Metadata = {
  title: 'On-board',
  description: 'Follow a saved journey with your phone’s GPS, without mobile data.',
  robots: { index: false, follow: false },
};

/** Static shell (cached by the service worker); all data comes from this device's saved journeys. */
export default function OnboardPage() {
  return (
    <div className="container-xxl pb-5">
      <PageHeader
        eyebrow="Offline"
        title="On-board"
        description="Your saved journeys, tracked with your phone's GPS. Works without mobile data once a journey is saved."
      />
      <OnboardApp />
    </div>
  );
}
