import { useId, useRef, useState, useEffect, type FormEvent, type ReactNode } from 'react';
import { ArrowUpDown, ChevronRight, Clock, Loader2, LocateFixed, MapPin, RadioTower, Search, TrainFront, X } from 'lucide-react';
import { api } from '@/lib/api/client';
import type { Paginated, Station, Train } from '@/lib/api/types';
import { formatKm } from '@/lib/journey/distance';
import { useNearbyStations, type NearbyState } from './nearby';
import { addRecentStation, addRecentTrain, clearRecentTrains, readRecentStations, readRecentTrains, type RecentStation, type RecentTrain } from './recent';

const MIN_CHARS = 2;
const CODE = /^[A-Za-z0-9]{1,8}$/;
const TRAIN_NUMBER = /^\d{5}$/;

/** What a station field holds once chosen: from a search, the recent list or the nearby list. */
type StationPick = Pick<Station, 'code' | 'name'> & { state: string | null };

const searchStations = (q: string, signal: AbortSignal) =>
  api.get<Paginated<Station>>('/stations/search', { params: { q, per_page: 6 }, signal }).then((r) => r.data.data);
const searchTrains = (q: string, signal: AbortSignal) =>
  api.get<Paginated<Train>>('/trains/search', { params: { q, per_page: 6 }, signal }).then((r) => r.data.data);

const stationLabel = (s: StationPick) => `${s.name} (${s.code})`;
const closeKeyboard = () => (document.activeElement instanceof HTMLElement ? document.activeElement.blur() : undefined);
const toRecentTrain = (t: Train): RecentTrain => ({ number: t.train_number, name: t.name, from: t.source?.code ?? null, to: t.destination?.code ?? null });

/** Station field state and the shared recent/nearby lists shown when a field is tapped. */
interface StationLists {
  recent: RecentStation[];
  nearby: NearbyState;
  loadNearby: () => void;
  loadNearbyIfAllowed: () => void;
  remember: (station: StationPick) => void;
}

/**
 * The app's first screen: trains between two stations, a train, a station's departure board, and the last trains
 * searched. Results open on the website (in-app browser), so searching needs a connection.
 */
export function Home({ open }: { open: (href: string) => void }) {
  const [trains, setTrains] = useState<RecentTrain[]>(readRecentTrains);
  const [stations, setStations] = useState<RecentStation[]>(readRecentStations);
  const nearby = useNearbyStations();

  const lists: StationLists = {
    recent: stations,
    nearby: nearby.state,
    loadNearby: nearby.load,
    loadNearbyIfAllowed: nearby.loadIfAllowed,
    remember: (s) => setStations((list) => addRecentStation(list, { code: s.code, name: s.name, state: s.state ?? null })),
  };

  const openTrain = (train: RecentTrain) => {
    setTrains((list) => addRecentTrain(list, train));
    open(`/trains/${encodeURIComponent(train.number)}`);
  };

  const openTrainNumber = (number: string) => {
    open(`/trains/${number}`);
    // Typed without picking a suggestion: the history entry needs the train's name and route.
    api
      .get<{ data: Train }>(`/trains/${number}`)
      .then((r) => setTrains((list) => addRecentTrain(list, toRecentTrain(r.data.data))))
      .catch(() => undefined);
  };

  return (
    <div className="d-flex flex-column gap-3">
      <RouteSearch lists={lists} open={open} />
      <TrainSearch onTrain={(t) => openTrain(toRecentTrain(t))} onNumber={openTrainNumber} onQuery={(q) => open(`/trains?q=${encodeURIComponent(q)}`)} />
      <StationBoardSearch lists={lists} open={open} />
      <TrainHistory trains={trains} onOpen={openTrain} onClear={() => setTrains(clearRecentTrains())} />
    </div>
  );
}

function RouteSearch({ lists, open }: { lists: StationLists; open: (href: string) => void }) {
  const [from, setFrom] = useState<Picked<StationPick>>(EMPTY);
  const [to, setTo] = useState<Picked<StationPick>>(EMPTY);
  const [error, setError] = useState<string | null>(null);

  const code = (p: Picked<StationPick>) => p.item?.code ?? (CODE.test(p.text.trim()) ? p.text.trim().toUpperCase() : null);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const a = code(from);
    const b = code(to);
    if (!a || !b) return setError('Pick both stations from the suggestions (or type their station codes).');
    if (a === b) return setError('From and To are the same station.');
    setError(null);
    open(`/routes?from=${encodeURIComponent(a)}&to=${encodeURIComponent(b)}`);
  };

  return (
    <form className="rv-card rv-card-tight rv-home-route" onSubmit={submit} aria-label="Trains between stations">
      <div className="rv-home-route-fields">
        <span className="rv-home-route-line" aria-hidden />
        <StationField label="From station" value={from} onChange={setFrom} lists={lists} />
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
        <StationField label="To station" value={to} onChange={setTo} lists={lists} />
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

function TrainSearch({ onTrain, onNumber, onQuery }: { onTrain: (t: Train) => void; onNumber: (n: string) => void; onQuery: (q: string) => void }) {
  const [value, setValue] = useState<Picked<Train>>(EMPTY);
  const find = (picked: Picked<Train>) => {
    const text = picked.text.trim();
    if (!picked.item && !text) return;
    if (picked.item) onTrain(picked.item);
    else if (TRAIN_NUMBER.test(text)) onNumber(text);
    else onQuery(text);
    // The search moves to history: back on Home the field is empty and the keyboard closed.
    setValue(EMPTY);
    closeKeyboard();
  };
  return (
    <SearchRow icon={<TrainFront size={22} aria-hidden />} onSubmit={() => find(value)} name="Search trains">
      <Autocomplete
        label="Train No. / Train Name"
        value={value}
        onChange={setValue}
        onPick={find}
        search={searchTrains}
        describe={(t) => ({ primary: `${t.train_number} · ${t.name}`, secondary: [t.source?.code, t.destination?.code].filter(Boolean).join(' → ') })}
        display={(t) => `${t.train_number} ${t.name}`}
        inputMode="search"
      />
    </SearchRow>
  );
}

function StationBoardSearch({ lists, open }: { lists: StationLists; open: (href: string) => void }) {
  const [value, setValue] = useState<Picked<StationPick>>(EMPTY);
  const find = (picked: Picked<StationPick>) => {
    const text = picked.text.trim();
    if (!picked.item && !text) return;
    if (picked.item) open(`/stations/${encodeURIComponent(picked.item.code)}`);
    else open(`/stations?q=${encodeURIComponent(text)}`);
    // The station is in the recent list now: back on Home the field is empty and the keyboard closed.
    setValue(EMPTY);
    closeKeyboard();
  };
  return (
    <SearchRow icon={<RadioTower size={22} aria-hidden />} onSubmit={() => find(value)} name="Search station departure boards">
      <StationField label="Station departure board" value={value} onChange={setValue} onPick={find} lists={lists} />
    </SearchRow>
  );
}

/** Station input: API suggestions while typing; the recent and nearby stations when tapped empty. */
function StationField({
  label,
  value,
  onChange,
  onPick,
  lists,
}: {
  label: string;
  value: Picked<StationPick>;
  onChange: (value: Picked<StationPick>) => void;
  onPick?: (value: Picked<StationPick>) => void;
  lists: StationLists;
}) {
  return (
    <Autocomplete<StationPick>
      label={label}
      value={value}
      onChange={(next) => {
        if (next.item) lists.remember(next.item);
        onChange(next);
      }}
      onPick={onPick}
      onFocus={lists.loadNearbyIfAllowed}
      search={searchStations}
      describe={(s) => ({ primary: stationLabel(s), secondary: s.state ?? '' })}
      display={stationLabel}
      idle={(pick) => <StationShortcuts lists={lists} pick={pick} />}
    />
  );
}

function StationShortcuts({ lists, pick }: { lists: StationLists; pick: (station: StationPick) => void }) {
  const { recent, nearby } = lists;
  return (
    <>
      {recent.length > 0 && (
        <li role="presentation" className="rv-home-suggestions-head">
          Recent
        </li>
      )}
      {recent.map((s) => (
        <li key={`recent-${s.code}`} role="option" aria-selected={false}>
          <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(s)}>
            <Clock size={14} className="text-faint flex-shrink-0" aria-hidden />
            <span className="flex-grow-1 min-w-0 text-truncate">{stationLabel(s)}</span>
          </button>
        </li>
      ))}
      <li role="presentation" className="rv-home-suggestions-head">
        Near you
      </li>
      {nearby.status === 'done' &&
        (nearby.stations.length > 0 ? (
          nearby.stations.map((s) => (
            <li key={`near-${s.code}`} role="option" aria-selected={false}>
              <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(s)}>
                <MapPin size={14} className="text-faint flex-shrink-0" aria-hidden />
                <span className="flex-grow-1 min-w-0 text-truncate">{stationLabel(s)}</span>
                <span className="rv-mono small text-muted-rv flex-shrink-0" title="Straight-line distance from your approximate position">
                  {formatKm(s.distance_km)}
                </span>
              </button>
            </li>
          ))
        ) : (
          <li role="presentation" className="rv-home-suggestions-note">
            No passenger stations within 25 km.
          </li>
        ))}
      {(nearby.status === 'locating' || nearby.status === 'loading') && (
        <li role="presentation" className="rv-home-suggestions-note">
          <Loader2 size={14} className="rv-spin" aria-hidden /> {nearby.status === 'locating' ? 'Finding your position…' : 'Finding stations…'}
        </li>
      )}
      {(nearby.status === 'idle' || nearby.status === 'error') && (
        <li role="option" aria-selected={false}>
          <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={lists.loadNearby}>
            <LocateFixed size={14} className="rv-home-accent flex-shrink-0" aria-hidden />
            <span className="flex-grow-1 min-w-0">
              Show stations near me
              {nearby.status === 'error' && <span className="d-block small text-warning">{nearby.message}</span>}
              <span className="d-block small text-faint">Uses your position once; it is not stored.</span>
            </span>
          </button>
        </li>
      )}
      {nearby.status === 'denied' && (
        <li role="presentation" className="rv-home-suggestions-note">
          Location access is off for RailVerse. Allow it in Android settings to see nearby stations.
        </li>
      )}
    </>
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

/** The last five trains searched: number and name, origin - destination codes. */
function TrainHistory({ trains, onOpen, onClear }: { trains: RecentTrain[]; onOpen: (t: RecentTrain) => void; onClear: () => void }) {
  if (trains.length === 0) return null;
  return (
    <section className="rv-card rv-card-tight rv-home-history" aria-label="Search history">
      <div className="d-flex justify-content-between align-items-center">
        <h2 className="rv-home-label mb-0">Search history</h2>
        <button type="button" className="btn btn-sm btn-link text-faint p-0" onClick={onClear}>
          Clear
        </button>
      </div>
      <ul className="list-unstyled mb-0 rv-home-recent">
        {trains.map((t) => (
          <li key={t.number}>
            <button type="button" onClick={() => onOpen(t)} aria-label={`${t.number} ${t.name}${t.from && t.to ? `, ${t.from} to ${t.to}` : ''}`}>
              <span className="flex-grow-1 min-w-0 text-truncate">
                <span className="rv-mono">{t.number}</span> {t.name}
              </span>
              {t.from && t.to && (
                <span className="rv-mono small text-muted-rv flex-shrink-0">
                  {t.from} - {t.to}
                </span>
              )}
              <ChevronRight size={18} className="rv-home-recent-chevron flex-shrink-0" aria-hidden />
            </button>
          </li>
        ))}
      </ul>
    </section>
  );
}

/** Text typed in a field and, once chosen from the suggestions, the item it stands for. */
type Picked<T> = { text: string; item: T | null };
const EMPTY = { text: '', item: null };

/**
 * Input with API suggestions while typing (needs a connection; without one it is a plain text field). `idle` is
 * shown instead while the field is tapped with less than two characters.
 */
function Autocomplete<T>({
  label,
  value,
  onChange,
  onPick,
  onFocus,
  search,
  describe,
  display,
  idle,
  inputMode,
}: {
  label: string;
  value: Picked<T>;
  onChange: (value: Picked<T>) => void;
  onPick?: (value: Picked<T>) => void;
  onFocus?: () => void;
  search: (q: string, signal: AbortSignal) => Promise<T[]>;
  describe: (item: T) => { primary: string; secondary: string };
  display: (item: T) => string;
  idle?: (pick: (item: T) => void) => ReactNode;
  inputMode?: 'search' | 'text';
}) {
  const id = useId();
  const [results, setResults] = useState<T[]>([]);
  const [loading, setLoading] = useState(false);
  const [focused, setFocused] = useState(false);
  const blurTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const query = value.item ? '' : value.text.trim();
  const typing = query.length >= MIN_CHARS;

  useEffect(() => {
    if (!typing) return;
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
  }, [query, typing, search]);

  const pick = (item: T) => {
    const next = { text: display(item), item };
    onChange(next);
    setResults([]);
    setFocused(false);
    onPick?.(next);
  };

  const shown = focused && typing ? results : [];
  const idleList = focused && !typing && !value.item && idle ? idle(pick) : null;
  const listOpen = shown.length > 0 || idleList !== null;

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
        aria-expanded={listOpen}
        aria-controls={`${id}-list`}
        aria-autocomplete="list"
        onChange={(e) => onChange({ text: e.target.value, item: null })}
        onFocus={() => {
          if (blurTimer.current) clearTimeout(blurTimer.current);
          setFocused(true);
          onFocus?.();
        }}
        onBlur={() => {
          // Let a tap on a suggestion land before the list closes.
          blurTimer.current = setTimeout(() => setFocused(false), 150);
        }}
      />
      {loading && typing && <Loader2 size={16} className="rv-spin text-faint flex-shrink-0" aria-hidden />}
      {value.text && (
        <button type="button" className="rv-home-clear" aria-label={`Clear ${label}`} onClick={() => onChange(EMPTY)}>
          <X size={18} aria-hidden />
        </button>
      )}
      {listOpen && (
        <ul id={`${id}-list`} role="listbox" aria-label={`${label} suggestions`} className="rv-home-suggestions list-unstyled mb-0">
          {idleList ??
            shown.map((item, i) => {
              const d = describe(item);
              return (
                <li key={i} role="option" aria-selected={false}>
                  <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(item)}>
                    <span className="flex-grow-1 min-w-0">
                      <span className="d-block text-truncate">{d.primary}</span>
                      {d.secondary && <span className="d-block small text-faint text-truncate">{d.secondary}</span>}
                    </span>
                  </button>
                </li>
              );
            })}
        </ul>
      )}
    </div>
  );
}
