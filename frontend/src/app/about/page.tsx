import type { Metadata } from 'next';
import { LOCATION_LABELS } from '@/lib/format';
import { PageHeader } from '@/components/ui/PageHeader';
import { LocationBadge } from '@/components/ui/Badges';

export const metadata: Metadata = {
  title: 'About & data sources',
  description: 'How RailVerse 3D sources railway data, how positions are classified, and what the platform does not claim.',
  alternates: { canonical: '/about' },
};

const SOURCES = [
  {
    name: 'datameet/railways',
    use: 'Stations, coordinates, trains and timetables (including pass-through timing points).',
    license: 'CC0 1.0 — public domain dedication',
    note: 'Community dataset collected around 2016. It is historical: train numbers, timings, stops and running days may have changed.',
    url: 'https://github.com/datameet/railways',
  },
  {
    name: 'Natural Earth',
    use: "Land outlines and India's boundary on the globe (India point-of-view edition).",
    license: 'Public domain',
    note: 'Simplified for fast rendering.',
    url: 'https://www.naturalearthdata.com/',
  },
  {
    name: 'Live running data',
    use: 'Reported running status, delays and positions.',
    license: 'Third-party service',
    note: 'Live running status, delays, platforms and passenger tools come from a third-party railway data service that combines crowdsourced and official information. It can lag or contain errors, so every position is labelled reported or estimated.',
  },
];

export default function AboutPage() {
  return (
    <div className="container-xxl pb-5">
      <PageHeader
        eyebrow="About"
        title="Honest railway data, beautifully presented"
        description="RailVerse 3D is an independent project for exploring India's railway network. It is not affiliated with Indian Railways, CRIS, NTES or IRCTC."
      />

      <div className="row g-4">
        <div className="col-lg-7">
          <section className="rv-card mb-4">
            <h2 className="h5">How positions are labelled</h2>
            <p className="text-muted-rv small">
              Every train position carries one of four labels, a data source and a timestamp. Estimated or timetable positions are never
              shown as GPS or live positions.
            </p>
            <ul className="list-unstyled d-flex flex-column gap-3 mb-0">
              {(Object.keys(LOCATION_LABELS) as (keyof typeof LOCATION_LABELS)[]).map((type) => (
                <li key={type} className="d-flex gap-3 align-items-start">
                  <span style={{ minWidth: 96 }}>
                    <LocationBadge type={type} />
                  </span>
                  <span className="small">{LOCATION_LABELS[type].description}</span>
                </li>
              ))}
              <li className="d-flex gap-3 align-items-start">
                <span style={{ minWidth: 96 }}>
                  <LocationBadge type="reported" passengers={1} />
                </span>
                <span className="small">
                  Position shared by passengers on that train who chose to share their phone&apos;s GPS, with the number of phones. Checked against the
                  route and timetable, but not an official report.
                </span>
              </li>
            </ul>
          </section>

          <section className="rv-card mb-4" id="sharing">
            <h2 className="h5">Sharing your position</h2>
            <p className="small text-muted-rv">
              On the On-board page you can choose to share your phone&apos;s position for a journey, so other passengers see where the train is.
              It is off unless you turn it on, and you can turn it off at any time.
            </p>
            <ul className="small text-muted-rv mb-0">
              <li>Sent only while GPS tracking is on and you have a connection: position, accuracy, speed and time, with the train and date.</li>
              <li>
                In the Android app, also the IDs of the mobile network towers your phone sees at that moment (network, area and tower number, nothing
                about your phone or SIM). We keep only a running average of where each tower is seen from along the line, so later a phone without GPS
                can be placed approximately. Such a position is always shown as an estimate.
              </li>
              <li>No name, account, contacts or IP address is stored. A random code, new each time you turn sharing on, links your points for one journey.</li>
              <li>Your points are deleted after one hour. Others only see the train&apos;s position, combined from everyone sharing, never your track.</li>
              <li>A position that does not fit the train&apos;s route or timetable is not used.</li>
            </ul>
          </section>

          <section className="rv-card">
            <h2 className="h5">What we do not claim</h2>
            <ul className="small text-muted-rv mb-0">
              <li>No invented positions, speeds, delays, platform numbers or arrival times.</li>
              <li>Delay is shown only when a provider reports it. Speed is shown when a provider reports it or passengers&apos; phones measure it.</li>
              <li>Expected arrival is shown only when a reported delay exists; it is the scheduled time plus that delay.</li>
              <li>The open dataset has no running days, so a timetable projection may describe a train that does not run that day.</li>
              <li>Network lines join consecutive timetable points. They follow the route closely but are not surveyed track geometry.</li>
              <li>The development demo provider is labelled DEMO and never runs in production.</li>
            </ul>
          </section>
        </div>
        <div className="col-lg-5">
          <section className="rv-card">
            <h2 className="h5">Data sources</h2>
            <ul className="list-unstyled d-flex flex-column gap-3 mb-0">
              {SOURCES.map((s) => (
                <li key={s.name}>
                  {'url' in s && s.url ? (
                    <a href={s.url} target="_blank" rel="noopener noreferrer" className="fw-semibold">
                      {s.name}
                    </a>
                  ) : (
                    <span className="fw-semibold">{s.name}</span>
                  )}
                  <div className="small">{s.use}</div>
                  <div className="small text-faint">
                    {s.license}. {s.note}
                  </div>
                </li>
              ))}
            </ul>
          </section>
          <p className="small text-faint mt-3">
            Times are shown in Indian Standard Time (IST). Always confirm travel details with official Indian Railways channels.
          </p>
        </div>
      </div>
    </div>
  );
}
