'use client';

import { useRef, useState, type FormEvent } from 'react';
import axios from 'axios';
import { Check, Clock4, Ticket, XCircle } from 'lucide-react';
import { api } from '@/lib/api/client';
import { describeError } from '@/lib/api/errors';
import type { PnrPrediction, PnrStatus, ProviderPayload } from '@/lib/api/types';
import { formatJourneyDate } from '@/lib/journey/dates';
import { Banner } from '@/components/ui/Banner';
import { Skeleton } from '@/components/ui/Skeleton';

type Result =
  | { kind: 'status'; payload: ProviderPayload<PnrStatus> }
  | { kind: 'error'; message: string };

/**
 * PNR status lookup. The PNR is sent in a POST body, is not put in the URL, history or storage, and is
 * cleared from the page state when the result is dismissed.
 */
export function PnrLookup() {
  const [pnr, setPnr] = useState('');
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState<Result | null>(null);
  const [prediction, setPrediction] = useState<ProviderPayload<PnrPrediction> | null>(null);
  const [predicting, setPredicting] = useState(false);
  const [predictionError, setPredictionError] = useState<string | null>(null);
  const request = useRef<AbortController | null>(null);
  const digits = pnr.replace(/\D/g, '');
  const valid = digits.length === 10;

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (!valid || busy) return;
    request.current?.abort();
    const controller = new AbortController();
    request.current = controller;
    setBusy(true);
    setPrediction(null);
    setPredictionError(null);
    try {
      const r = await api.post<ProviderPayload<PnrStatus>>('/pnr', { pnr: digits }, { signal: controller.signal });
      setResult({ kind: 'status', payload: r.data });
    } catch (error) {
      if (!axios.isCancel(error)) setResult({ kind: 'error', message: describeError(error) });
    } finally {
      if (request.current === controller) setBusy(false);
    }
  };

  const predict = async () => {
    setPredicting(true);
    setPredictionError(null);
    try {
      const r = await api.post<ProviderPayload<PnrPrediction>>('/pnr/prediction', { pnr: digits });
      setPrediction(r.data);
    } catch (error) {
      setPredictionError(describeError(error));
    } finally {
      setPredicting(false);
    }
  };

  const clear = () => {
    setPnr('');
    setResult(null);
    setPrediction(null);
    setPredictionError(null);
  };

  const status = result?.kind === 'status' && result.payload.meta.status === 'ok' ? result.payload.data : null;
  const waitlisted = status?.passengers.some((p) => p.waitlisted || p.rac) ?? false;

  return (
    <div className="row g-4">
      <div className="col-lg-5">
        <form className="rv-card" onSubmit={submit} autoComplete="off">
          <label htmlFor="pnr" className="rv-stat-label mb-1 d-block">
            10-digit PNR
          </label>
          <div className="d-flex gap-2">
            <input
              id="pnr"
              name="pnr"
              inputMode="numeric"
              autoComplete="off"
              className="form-control form-control-lg rv-mono"
              value={pnr}
              onChange={(e) => setPnr(e.target.value.replace(/[^\d\s-]/g, '').slice(0, 14))}
              placeholder="e.g. 4512 345 678"
              aria-describedby="pnr-privacy"
              required
            />
            <button type="submit" className="btn btn-rv btn-lg" disabled={!valid || busy}>
              Check
            </button>
          </div>
          <p id="pnr-privacy" className="small text-faint mt-2 mb-0">
            RailVerse sends your PNR to a third-party railway data service to look it up and does not store it, log it or keep it in this page&apos;s address.
          </p>
        </form>
      </div>

      <div className="col-lg-7" aria-live="polite">
        {busy && <Skeleton height={160} />}
        {!busy && result?.kind === 'error' && <Banner tone="warn">{result.message}</Banner>}
        {!busy && result?.kind === 'status' && !status && <Banner tone="warn">{result.payload.meta.message}</Banner>}
        {!busy && status && (
          <section className="rv-card" aria-label="PNR status">
            <div className="d-flex flex-wrap justify-content-between gap-2 mb-3">
              <div>
                <h2 className="h5 mb-1 d-flex align-items-center gap-2">
                  <Ticket size={17} aria-hidden />
                  <span className="rv-mono text-info">{status.train.number}</span> {status.train.name}
                </h2>
                <div className="small text-muted-rv">
                  {status.train.boarding?.name ?? status.train.boarding?.code ?? status.train.source?.code} →{' '}
                  {status.train.reserved_to?.name ?? status.train.reserved_to?.code ?? status.train.destination?.code}
                  {status.journey.date && <> · {formatJourneyDate(status.journey.date)}</>}
                  {status.journey.class && <> · {status.journey.class}</>}
                  {status.journey.quota && <> · {status.journey.quota}</>}
                </div>
              </div>
              <span className="rv-chip">{status.chart.status ?? (status.chart.prepared ? 'Chart prepared' : 'Chart not prepared')}</span>
            </div>
            <div className="table-responsive">
              <table className="table rv-table align-middle mb-0">
                <thead>
                  <tr>
                    <th scope="col">Passenger</th>
                    <th scope="col">Booked</th>
                    <th scope="col">Current</th>
                    <th scope="col">Coach / berth</th>
                  </tr>
                </thead>
                <tbody>
                  {status.passengers.map((p, i) => (
                    <tr key={p.number ?? i}>
                      <td>{p.number ?? i + 1}</td>
                      <td className="rv-mono small">{p.booking_status ?? '—'}</td>
                      <td className="rv-mono small">
                        {p.confirmed ? <Check size={13} className="text-success me-1" aria-hidden /> : p.cancelled ? <XCircle size={13} className="text-danger me-1" aria-hidden /> : null}
                        {p.current_status ?? '—'}
                      </td>
                      <td className="rv-mono small">
                        {[p.coach, p.berth ? `${p.berth}${p.berth_type ? ` ${p.berth_type}` : ''}` : null].filter(Boolean).join(' · ') || '—'}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {waitlisted && !prediction && (
              <button type="button" className="btn btn-sm btn-rv-ghost mt-3" onClick={predict} disabled={predicting}>
                <Clock4 size={13} aria-hidden /> {predicting ? 'Estimating…' : 'Estimate confirmation chance'}
              </button>
            )}
            {predictionError && <p className="small text-warning mt-3 mb-0">{predictionError}</p>}
            {prediction && (
              <div className="mt-3 small">
                {prediction.meta.status === 'ok' && prediction.data ? (
                  <>
                    <div className="fw-semibold">
                      {prediction.data.summary ?? `Estimated confirmation chance: ${Math.round(prediction.data.probability * 100)}%`}
                    </div>
                    <div className="text-faint">{prediction.meta.notice}</div>
                  </>
                ) : (
                  <div className="text-muted-rv">{prediction.meta.message}</div>
                )}
              </div>
            )}

            <div className="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
              <p className="small text-faint mb-0">
                {result?.kind === 'status' && result.payload.meta.notice} Confirm on IRCTC or the Indian Railways enquiry service.
              </p>
              <button type="button" className="btn btn-sm btn-rv-ghost" onClick={clear}>
                Clear
              </button>
            </div>
          </section>
        )}
      </div>
    </div>
  );
}
