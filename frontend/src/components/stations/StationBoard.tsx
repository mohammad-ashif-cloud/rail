import Link from 'next/link';
import { connection } from 'next/server';
import { getStationBoard } from '@/lib/api/server';
import { describeError } from '@/lib/api/errors';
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
    <section className="rv-card" aria-label="Scheduled arrivals and departures">
      <div className="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 className="h5 mb-0">Next 4 hours</h2>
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
      <p className="small text-faint mb-0 mt-2">Platform numbers are not shown: no reliable source provides them.</p>
    </section>
  );
}
