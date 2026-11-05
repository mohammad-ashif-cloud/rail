import { useState } from 'react';
import { Download } from 'lucide-react';
import { ApiError, describeError } from '@/lib/api/errors';
import { todayInIndia } from '@/lib/format';
import { downloadPack } from '@/lib/onboard/download';
import type { JourneyPack } from '@/lib/onboard/pack';
import { savePack } from '@/lib/onboard/store';

/** Downloads a journey (route, timetable, current status) into the phone's storage while there is data. */
export function AddJourney({ onAdded }: { onAdded: (pack: JourneyPack) => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const form = e.currentTarget;
    const data = new FormData(form);
    setBusy(true);
    setError(null);
    try {
      const pack = await downloadPack(String(data.get('train')), String(data.get('date')));
      await savePack(pack);
      onAdded(pack);
      form.reset();
    } catch (err) {
      setError(err instanceof Error && !(err instanceof ApiError) ? err.message : describeError(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="rv-card mb-3" aria-label="Add a journey">
      <h2 className="h6 mb-2">Add a journey</h2>
      <form onSubmit={submit} className="row g-2 align-items-end">
        <div className="col-5">
          <label htmlFor="rv-add-train" className="form-label small text-muted-rv mb-1">
            Train number
          </label>
          <input id="rv-add-train" name="train" className="form-control form-control-sm rv-mono" required pattern="[0-9A-Za-z]{4,6}" inputMode="numeric" autoComplete="off" />
        </div>
        <div className="col-7">
          <label htmlFor="rv-add-date" className="form-label small text-muted-rv mb-1">
            Journey start date
          </label>
          <input id="rv-add-date" name="date" type="date" className="form-control form-control-sm" required defaultValue={todayInIndia()} />
        </div>
        <div className="col-12">
          <button type="submit" className="btn btn-sm btn-rv" disabled={busy}>
            <Download size={14} aria-hidden /> {busy ? 'Downloading…' : 'Save for offline'}
          </button>
        </div>
      </form>
      {error && (
        <p className="small text-danger mt-2 mb-0" role="alert">
          {error}
        </p>
      )}
      <p className="small text-faint mt-2 mb-0">Needs a connection once. After that the journey works without mobile data.</p>
    </section>
  );
}
