import { useEffect, useId, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { ArrowUpDown, ChevronRight, Clock, Loader2, RadioTower, Search, TrainFront, Warehouse, X } from 'lucide-react';
import { api } from '@/lib/api/client';
import type { Paginated, Station, StationRef, Train } from '@/lib/api/types';
import { addRecent, clearRecent, readRecent, type RecentSearch } from './recent';

const MIN_CHARS = 2;
const CODE = /^[A-Za-z0-9]{1,8}$/;

const searchStations = (q: string, signal: AbortSignal) =>
  api.get<Paginated<Station>>('/stations/search', { params: { q, per_page: 6 }, signal }).then((r) => r.data.data);
const searchTrains = (q: string, signal: AbortSignal) =>
  api.get<Paginated<Train>>('/trains/search', { params: { q, per_page: 6 }, signal }).then((r) => r.data.data);

const stationLabel = (s: StationRef) => `${s.name} (${s.code})`;

/**
 * The app's first screen: trains between two stations, a train, a station's departure board, and recent searches.
 * Results open on the website (in-app browser), so searching needs a connection; suggestions come from the API.
 */
export function Home({ open }: { open: (href: string) => void }) {
  const [recent, setRecent] = useState<RecentSearch[]>(readRecent);

  const go = (entry: RecentSearch) => {
    setRecent((list) => addRecent(list, entry));
    open(entry.href);
  };

  return (
    <div className="d-flex flex-column gap-3">
      <RouteSearch onFind={go} />
      <TrainSearch onFind={go} />
      <StationBoardSearch onFind={go} />
      <RecentList
        recent={recent}
        onOpen={go}
        onClear={() => setRecent(clearRecent())}
      />
    </div>
  );
}

function RouteSearch({ onFind }: { onFind: (entry: RecentSearch) => void }) {
  const [from, setFrom] = useState<Picked<Station>>(EMPTY);
  const [to, setTo] = useState<Picked<Station>>(EMPTY);
  const [error, setError] = useState<string | null>(null);

  const code = (p: Picked<Station>) => p.item?.code ?? (CODE.test(p.text.trim()) ? p.text.trim().toUpperCase() : null);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const a = code(from);
    const b = code(to);
    if (!a || !b) return setError('Pick both stations from the suggestions (or type their station codes).');
    if (a === b) return setError('From and To are the same station.');
    setError(null);
    onFind({
      kind: 'route',
      href: `/routes?from=${encodeURIComponent(a)}&to=${encodeURIComponent(b)}`,
      primary: `${from.item?.name ?? a} → ${to.item?.name ?? b}`,
      secondary: `${a} - ${b}`,
    });
  };

  return (
    <form className="rv-card rv-card-tight rv-home-route" onSubmit={submit} aria-label="Trains between stations">
      <div className="rv-home-route-fields">
        <span className="rv-home-route-line" aria-hidden />
        <Autocomplete
          label="From station"
          value={from}
          onChange={setFrom}
          search={searchStations}
          describe={(s) => ({ primary: stationLabel(s), secondary: s.state ?? '' })}
          display={stationLabel}
        />
        <div className="rv-home-route-divider">
          <button
            type="button"
            className="rv-home-swap"
            aria-label="Swap From and To"
            onClick={() => {
              setFrom(to);
              setTo(from);
            }}
          >
            <ArrowUpDown size={18} aria-hidden />
          </button>
        </div>
        <Autocomplete
          label="To station"
          value={to}
          onChange={setTo}
          search={searchStations}
          describe={(s) => ({ primary: stationLabel(s), secondary: s.state ?? '' })}
          display={stationLabel}
        />
      </div>
      {error && (
        <p className="small text-danger mb-2" role="alert">
          {error}
        </p>
      )}
      <button type="submit" className="btn btn-rv w-100 mt-1">
        Find trains
      </button>
    </form>
  );
}

function TrainSearch({ onFind }: { onFind: (entry: RecentSearch) => void }) {
  const [value, setValue] = useState<Picked<Train>>(EMPTY);
  const find = (picked: Picked<Train>) => {
    const t = picked.item;
    const text = picked.text.trim();
    if (t) {
      onFind({
        kind: 'train',
        href: `/trains/${encodeURIComponent(t.train_number)}`,
        primary: `${t.train_number} ${t.name}`,
        secondary: [t.source?.code, t.destination?.code].filter(Boolean).join(' - '),
      });
    } else if (/^\d{5}$/.test(text)) {
      onFind({ kind: 'train', href: `/trains/${text}`, primary: `Train ${text}` });
    } else if (text) {
      onFind({ kind: 'train', href: `/trains?q=${encodeURIComponent(text)}`, primary: `Trains matching “${text}”` });
    }
  };
  return (
    <SearchRow icon={<TrainFront size={22} aria-hidden />} onSubmit={() => find(value)} name="Search trains">
      <Autocomplete
        label="Train No. / Train Name"
        value={value}
        onChange={setValue}
        onPick={(picked) => find(picked)}
        search={searchTrains}
        describe={(t) => ({ primary: `${t.train_number} · ${t.name}`, secondary: [t.source?.code, t.destination?.code].filter(Boolean).join(' → ') })}
        display={(t) => `${t.train_number} ${t.name}`}
        inputMode="search"
      />
    </SearchRow>
  );
}

function StationBoardSearch({ onFind }: { onFind: (entry: RecentSearch) => void }) {
  const [value, setValue] = useState<Picked<Station>>(EMPTY);
  const find = (picked: Picked<Station>) => {
    const s = picked.item;
    const text = picked.text.trim();
    if (s) onFind({ kind: 'station', href: `/stations/${encodeURIComponent(s.code)}`, primary: `${s.name} (${s.code})`, secondary: 'Departure board' });
    else if (text) onFind({ kind: 'station', href: `/stations?q=${encodeURIComponent(text)}`, primary: `Stations matching “${text}”` });
  };
  return (
    <SearchRow icon={<RadioTower size={22} aria-hidden />} onSubmit={() => find(value)} name="Search station departure boards">
      <Autocomplete
        label="Station departure board"
        value={value}
        onChange={setValue}
        onPick={(picked) => find(picked)}
        search={searchStations}
        describe={(s) => ({ primary: stationLabel(s), secondary: s.state ?? '' })}
        display={stationLabel}
      />
    </SearchRow>
  );
}

function SearchRow({ icon, name, onSubmit, children }: { icon: ReactNode; name: string; onSubmit: () => void; children: ReactNode }) {
  return (
    <form
      className="rv-card rv-card-tight rv-home-search"
      aria-label={name}
      onSubmit={(e) => {
        e.preventDefault();
        onSubmit();
      }}
    >
      <span className="rv-home-search-icon">{icon}</span>
      <div className="flex-grow-1 min-w-0">{children}</div>
      <button type="submit" className="btn btn-rv rv-home-search-btn" aria-label={name}>
        <Search size={20} aria-hidden />
      </button>
    </form>
  );
}

function RecentList({ recent, onOpen, onClear }: { recent: RecentSearch[]; onOpen: (r: RecentSearch) => void; onClear: () => void }) {
  if (recent.length === 0) return null;
  const Icon = { train: TrainFront, station: Warehouse, route: Clock } as const;
  return (
    <section className="rv-card rv-card-tight" aria-label="Search history">
      <div className="d-flex justify-content-between align-items-center mb-1">
        <h2 className="rv-home-label mb-0">Search history</h2>
        <button type="button" className="btn btn-sm btn-link text-faint p-0" onClick={onClear}>
          Clear
        </button>
      </div>
      <ul className="list-unstyled mb-0 rv-home-recent">
        {recent.map((r) => {
          const KindIcon = Icon[r.kind];
          return (
            <li key={r.href}>
              <button type="button" onClick={() => onOpen(r)}>
                <KindIcon size={15} className="text-faint flex-shrink-0" aria-hidden />
                <span className="flex-grow-1 min-w-0 text-truncate">{r.primary}</span>
                {r.secondary && <span className="rv-mono small text-muted-rv flex-shrink-0">{r.secondary}</span>}
                <ChevronRight size={16} className="rv-home-recent-chevron flex-shrink-0" aria-hidden />
              </button>
            </li>
          );
        })}
      </ul>
    </section>
  );
}

/** Text typed in a field and, once chosen from the suggestions, the item it stands for. */
type Picked<T> = { text: string; item: T | null };
const EMPTY = { text: '', item: null };

/** Input with API suggestions (needs a connection; without one it is a plain text field). */
function Autocomplete<T>({
  label,
  value,
  onChange,
  onPick,
  search,
  describe,
  display,
  inputMode,
}: {
  label: string;
  value: Picked<T>;
  onChange: (value: Picked<T>) => void;
  onPick?: (value: Picked<T>) => void;
  search: (q: string, signal: AbortSignal) => Promise<T[]>;
  describe: (item: T) => { primary: string; secondary: string };
  display: (item: T) => string;
  inputMode?: 'search' | 'text';
}) {
  const id = useId();
  const [results, setResults] = useState<T[]>([]);
  const [loading, setLoading] = useState(false);
  const [focused, setFocused] = useState(false);
  const blurTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const query = value.item ? '' : value.text.trim();

  useEffect(() => {
    if (query.length < MIN_CHARS) return;
    const controller = new AbortController();
    const timer = setTimeout(() => {
      setLoading(true);
      search(query, controller.signal)
        .then(setResults)
        .catch(() => setResults([]))
        .finally(() => {
          if (!controller.signal.aborted) setLoading(false);
        });
    }, 250);
    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [query, search]);

  const shown = focused && query.length >= MIN_CHARS ? results : [];
  const pick = (item: T) => {
    const next = { text: display(item), item };
    onChange(next);
    setResults([]);
    setFocused(false);
    onPick?.(next);
  };

  return (
    <div className="rv-home-field">
      <label htmlFor={id} className="visually-hidden">
        {label}
      </label>
      <input
        id={id}
        className="rv-home-input"
        placeholder={label}
        value={value.text}
        autoComplete="off"
        inputMode={inputMode}
        role="combobox"
        aria-expanded={shown.length > 0}
        aria-controls={`${id}-list`}
        aria-autocomplete="list"
        onChange={(e) => onChange({ text: e.target.value, item: null })}
        onFocus={() => {
          if (blurTimer.current) clearTimeout(blurTimer.current);
          setFocused(true);
        }}
        onBlur={() => {
          // Let a tap on a suggestion land before the list closes.
          blurTimer.current = setTimeout(() => setFocused(false), 150);
        }}
      />
      {loading && query.length >= MIN_CHARS && <Loader2 size={16} className="rv-spin text-faint flex-shrink-0" aria-hidden />}
      {value.text && (
        <button type="button" className="rv-home-clear" aria-label={`Clear ${label}`} onClick={() => onChange(EMPTY)}>
          <X size={18} aria-hidden />
        </button>
      )}
      {shown.length > 0 && (
        <ul id={`${id}-list`} role="listbox" aria-label={`${label} suggestions`} className="rv-home-suggestions list-unstyled mb-0">
          {shown.map((item, i) => {
            const d = describe(item);
            return (
              <li key={i} role="option" aria-selected={false}>
                <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(item)}>
                  <span className="d-block text-truncate">{d.primary}</span>
                  {d.secondary && <span className="d-block small text-faint text-truncate">{d.secondary}</span>}
                </button>
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}
