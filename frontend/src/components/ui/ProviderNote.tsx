import type { ProviderState } from '@/lib/api/useProvider';
import { formatLocalTime } from '@/lib/format';

/**
 * Source line for provider-backed data: who provided it, when we fetched it, and (when there is no data)
 * why. Data mapped only from the provider's documentation is flagged.
 */
export function ProviderNote<T>({ state, emptyText }: { state: ProviderState<T>; emptyText?: string }) {
  if (state.state === 'error') return <p className="small text-warning mb-0">{state.error}</p>;
  if (state.state !== 'done') return null;
  const { meta } = state.payload;
  return (
    <div className="small text-faint mt-2">
      {meta.status !== 'ok' && <p className="mb-1 text-muted-rv">{meta.status === 'not_found' && emptyText ? emptyText : meta.message}</p>}
      {meta.status === 'ok' && (
        <p className="mb-0">
          {meta.notice}
          {meta.fetched_at && <> Fetched {formatLocalTime(meta.fetched_at, true)} IST.</>}
          {!meta.verified_mapping && <span className="rv-badge ms-1" data-type="unknown" title="Mapped from the provider's documentation; not yet checked against a real response">Unverified mapping</span>}
        </p>
      )}
    </div>
  );
}
