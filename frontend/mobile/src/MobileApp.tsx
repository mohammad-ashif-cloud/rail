import { useCallback, useEffect, useState } from 'react';
import { House, Navigation, TrainTrack } from 'lucide-react';
import { siteUrl } from '@/lib/config';
import { describeError } from '@/lib/api/errors';
import { OnboardApp } from '@/components/onboard/OnboardApp';
import { downloadPack } from '@/lib/onboard/download';
import { getPack, savePack } from '@/lib/onboard/store';
import { AddJourney } from './AddJourney';
import { Home } from './Home';
import { openSite } from './openSite';
import { SITE_TABS, siteLink, type OnboardHandoff } from './site';

type Screen = 'home' | 'onboard';

/**
 * The Android app. Home (searches) and On-board (saved journeys, GPS tracking) are bundled in the APK; On-board works
 * without a connection. Search results and the Radar/PNR tabs open the website in the in-app browser.
 * Both screens stay mounted, so GPS tracking keeps running while Home is shown.
 */
export function MobileApp() {
  // A journey link (notification, website handoff) opens On-board; otherwise the app starts on Home.
  const [screen, setScreen] = useState<Screen>(() => (window.location.hash.length > 1 ? 'onboard' : 'home'));
  // Remounting On-board makes it re-read saved journeys and the URL after a handoff from the website.
  const [onboardKey, setOnboardKey] = useState(0);
  const [notice, setNotice] = useState<{ text: string; error?: boolean } | null>(null);

  useEffect(() => {
    const onHash = () => {
      if (window.location.hash.length > 1) setScreen('onboard');
    };
    window.addEventListener('hashchange', onHash);
    return () => window.removeEventListener('hashchange', onHash);
  }, []);

  const handoff = useCallback(async ({ packId, trainNumber, journeyDate, startGps }: OnboardHandoff) => {
    setScreen('onboard');
    if (!packId || !trainNumber || !journeyDate) return;
    try {
      // The in-app browser keeps its own storage: a journey saved on the website is downloaded again into the app.
      if (!(await getPack(packId))) {
        setNotice({ text: `Saving train ${trainNumber} (${journeyDate}) for offline…` });
        await savePack(await downloadPack(trainNumber, journeyDate));
      }
      window.history.replaceState(null, '', `${startGps ? '?start=gps' : ''}#${encodeURIComponent(packId)}`);
      setNotice(null);
      setOnboardKey((k) => k + 1);
    } catch (err) {
      setNotice({ text: `The journey could not be saved in the app: ${describeError(err)}`, error: true });
    }
  }, []);

  const open = (href: string) => {
    if (!navigator.onLine) {
      setNotice({ text: 'The website needs a connection. Saved journeys and GPS tracking work offline in On-board.', error: true });
      return;
    }
    setNotice(null);
    openSite(siteLink(siteUrl, href), siteUrl, (h) => void handoff(h)).catch((err) => setNotice({ text: describeError(err), error: true }));
  };

  const show = (next: Screen) => {
    setNotice(null);
    setScreen(next);
    window.scrollTo(0, 0);
  };

  return (
    <>
      <div className="container-xxl rv-app-main">
        <header className="rv-app-header">
          <span className="rv-brand-mark" aria-hidden>
            <TrainTrack size={17} strokeWidth={2.4} />
          </span>
          <span className="rv-brand">
            RailVerse{screen === 'onboard' && <small>On-board</small>}
          </span>
        </header>
        {notice && (
          <p className={`small mb-3 ${notice.error ? 'text-danger' : 'text-muted-rv'}`} role={notice.error ? 'alert' : 'status'}>
            {notice.text}
          </p>
        )}
        <div hidden={screen !== 'home'}>
          <Home open={open} />
        </div>
        <div hidden={screen !== 'onboard'}>
          <OnboardApp key={onboardKey} addJourney={(onAdded) => <AddJourney onAdded={onAdded} />} />
        </div>
      </div>
      <nav className="rv-app-tabs" aria-label="RailVerse">
        <button type="button" className="rv-app-tab" aria-current={screen === 'home' ? 'page' : undefined} onClick={() => show('home')}>
          <House size={20} aria-hidden />
          <span>Home</span>
        </button>
        {SITE_TABS.map(({ href, label, icon: Icon }) => (
          <button key={href} type="button" className="rv-app-tab" onClick={() => open(href)}>
            <Icon size={20} aria-hidden />
            <span>{label}</span>
          </button>
        ))}
        <button type="button" className="rv-app-tab" aria-current={screen === 'onboard' ? 'page' : undefined} onClick={() => show('onboard')}>
          <Navigation size={20} aria-hidden />
          <span>On-board</span>
        </button>
      </nav>
    </>
  );
}
