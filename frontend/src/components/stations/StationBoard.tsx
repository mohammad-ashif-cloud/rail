import Link from 'next/link';
import { connection } from 'next/server';
import { getStationBoard } from '@/lib/api/server';
import { describeError } from '@/lib/api/errors';
import type { BoardRow, LiveBoard as LiveBoardData, ProviderMeta, StationBoard as StationBoardResponse } from '@/lib/api/types';
import { formatDelay, formatLocalTime } from '@/lib/format';
import { Banner } from '@/components/ui/Banner';
import { StateMessage } from '@/components/ui/StateMessage';

/** Time-dependent board: rendered per request (inside <Suspense>). */
export async function StationBoard({ code }: { code: string }) {
  await connection();
  let board;
  try {
    board = await getStationBoard(code, 4);
  } catch (error) {
    return <StateMessage tone="error" title="Timetable unavailable" description={describeError(error)} />;
  }
  if (!board) return null;

  const rows = board.data.scheduled;

  return (
    <>
      {board.data.live && board.meta.live && <LiveBoard live={board.data.live} meta={board.meta.live} />}
      <ScheduledBoard board={board} rows={rows} />
    </>
  );
}

const LIVE_STATE: Record<string, string> = {
  'at-station': 'At platform',
  departed: 'Departed',
  upcoming: 'Expected',
  'not-started': 'Not started',
  scheduled: 'Scheduled',
};

function LiveBoard({ live, meta }: { live: LiveBoardData; meta: ProviderMeta }) {
  return (
    <section className="rv-card mb-3" aria-label="Live arrivals and departures">
      <div className="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 className="h5 mb-0">Live board</h2>
        <span className="rv-badge" data-type="reported">
          RailRadar · {live.window.from ?? '—'}–{live.window.to ?? '—'} IST
        </span>
      </div>
      {live.trains.length === 0 ? (
        <StateMessage title="No trains in this window" description="RailRadar lists no trains at this station in the current window." />
      ) : (
        <div className="table-responsive">
          <table className="table rv-table table-hover align-middle">
            <thead>
              <tr>
                <th scope="col">Train</th>
                <th scope="col" className="text-end">
                  Sched.
                </th>
                <th scope="col" className="text-end">
                  Expected
                </th>
                <th scope="col" className="text-end d-none d-sm-table-cell">
                  PF
                </th>
                <th scope="col" className="d-none d-md-table-cell">
                  Status
                </th>
              </tr>
            </thead>
            <tbody>
              {live.trains.map((t) => {
                const expected = t.live?.expected_departure ?? t.live?.expected_arrival ?? null;
                return (
                  <tr key={`${t.number}-${t.live?.journey_date ?? ''}-${t.scheduled_departure ?? t.scheduled_arrival}`}>
                    <td>
                      <span className="rv-mono text-info me-2">{t.number}</span>
                      <span className="text-body">{t.name}</span>
                      <div className="small text-faint">
                        {t.from ?? '—'} → {t.to ?? '—'}
                        {t.live?.journey_date && <> · journey of {t.live.journey_date}</>}
                      </div>
                    </td>
                    <td className="text-end rv-mono small">{t.scheduled_departure ?? t.scheduled_arrival ?? '—'}</td>
                    <td className="text-end rv-mono small">
                      {expected ? formatLocalTime(expected) : '—'}
                      {t.live?.delay_minutes != null && t.live.delay_minutes !== 0 && <div className="small text-warning">{formatDelay(t.live.delay_minutes)}</div>}
                    </td>
                    <td className="text-end small d-none d-sm-table-cell">{t.platform ?? '—'}</td>
                    <td className="small d-none d-md-table-cell">{(t.live?.state && LIVE_STATE[t.live.state]) ?? t.live?.state ?? '—'}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
      <p className="small text-faint mb-0 mt-2">
        {meta.notice} Platforms can change; follow station announcements.
        {meta.fetched_at && <> Fetched {formatLocalTime(meta.fetched_at, true)} IST.</>}
      </p>
    </section>
  );
}

function ScheduledBoard({ board, rows }: { board: StationBoardResponse; rows: BoardRow[] }) {
  return (
    <section className="rv-card" aria-label="Scheduled arrivals and departures">
      <div className="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 className="h5 mb-0">Timetable · next 4 hours</h2>
        <span className="rv-badge" data-type="scheduled">
          Timetable · {board.data.window.from}–{board.data.window.to} IST
        </span>
      </div>
      <Banner tone="info">{board.meta.notice}</Banner>
      {rows.length === 0 ? (
        <StateMessage title="No scheduled halts in this window" description="No trains in the dataset are timetabled to stop here in the next four hours." />
      ) : (
        <div className="table-responsive mt-3">
          <table className="table rv-table table-hover align-middle">
            <thead>
              <tr>
                <th scope="col">Train</th>
                <th scope="col" className="d-none d-md-table-cell">
                  From → To
                </th>
                <th scope="col" className="text-end">
                  Arr
                </th>
                <th scope="col" className="text-end">
                  Dep
                </th>
                <th scope="col" className="text-end d-none d-sm-table-cell">
                  Halt
                </th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={`${r.train_number}-${r.scheduled_departure ?? r.scheduled_arrival}`}>
                  <td>
                    <Link href={`/trains/${r.train_number}`} className="text-decoration-none">
                      <span className="rv-mono text-info me-2">{r.train_number}</span>
                      <span className="text-body">{r.train_name}</span>
                    </Link>
                  </td>
                  <td className="d-none d-md-table-cell small text-muted-rv">
                    {r.from?.code ?? '—'} → {r.to?.code ?? '—'}
                  </td>
                  <td className="text-end rv-mono">{r.is_origin ? <span className="text-faint">starts</span> : r.scheduled_arrival}</td>
                  <td className="text-end rv-mono">{r.is_destination ? <span className="text-faint">ends</span> : r.scheduled_departure}</td>
                  <td className="text-end d-none d-sm-table-cell small text-muted-rv">{r.halt_minutes ? `${r.halt_minutes} min` : '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <p className="small text-faint mb-0 mt-2">From the open dataset (about 2016); current platforms are on the live board when it is available.</p>
    </section>
  );
}
