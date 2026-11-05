import { ExternalLink, TrainTrack } from 'lucide-react';
import { siteUrl } from '@/lib/config';
import { OnboardApp } from '@/components/onboard/OnboardApp';
import { AddJourney } from './AddJourney';

/** The Android app: saved journeys and on-board tracking, bundled in the APK so it works without a connection. */
export function MobileApp() {
  return (
    <div className="container-xxl pb-5">
      <header className="rv-app-header">
        <span className="rv-brand-mark" aria-hidden>
          <TrainTrack size={17} strokeWidth={2.4} />
        </span>
        <span className="rv-brand">
          RailVerse<small>On-board</small>
        </span>
        {/* External links open in the phone's browser. */}
        <a href={siteUrl} className="ms-auto small d-inline-flex align-items-center gap-1" target="_blank" rel="noreferrer">
          Website <ExternalLink size={13} aria-hidden />
        </a>
      </header>
      <OnboardApp addJourney={(onAdded) => <AddJourney onAdded={onAdded} />} />
    </div>
  );
}
