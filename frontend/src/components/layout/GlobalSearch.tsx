'use client';

import { useRouter } from 'next/navigation';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { Loader2, Search, TrainFront, Warehouse } from 'lucide-react';
import { api } from '@/lib/api/client';
import { describeError } from '@/lib/api/errors';
import type { Paginated, Station, Train } from '@/lib/api/types';

interface Result {
  kind: 'train' | 'station';
  href: string;
  primary: string;
  secondary: string;
}

const MIN_CHARS = 2;

export function GlobalSearch() {
  const router = useRouter();
  const listId = useId();
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<Result[]>([]);
  const [status, setStatus] = useState<'idle' | 'loading' | 'done' | 'error'>('idle');
  const [error, setError] = useState('');
  const [active, setActive] = useState(-1);
  const [open, setOpen] = useState(false);
  const boxRef = useRef<HTMLDivElement>(null);

  const trimmed = query.trim();

  useEffect(() => {
    if (trimmed.length < MIN_CHARS) return;
    const controller = new AbortController();
    const timer = setTimeout(async () => {
      setStatus('loading');
      try {
        const params = { q: trimmed, per_page: 5 };
        const [trains, stations] = await Promise.all([
          api.get<Paginated<Train>>('/trains/search', { params, signal: controller.signal }),
          api.get<Paginated<Station>>('/stations/search', { params, signal: controller.signal }),
        ]);
        setResults([
          ...trains.data.data.map<Result>((t) => ({
            kind: 'train',
            href: `/trains/${t.train_number}`,
            primary: `${t.train_number} · ${t.name}`,
            secondary: [t.source?.code, t.destination?.code].filter(Boolean).join(' → '),
          })),
          ...stations.data.data.map<Result>((s) => ({
            kind: 'station',
            href: `/stations/${s.code}`,
            primary: `${s.name} (${s.code})`,
            secondary: s.state ?? '',
          })),
        ]);
        setActive(-1);
        setStatus('done');
      } catch (e) {
        if (controller.signal.aborted) return;
        setError(describeError(e));
        setStatus('error');
      }
    }, 250);
    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [trimmed]);

  useEffect(() => {
    const onClick = (e: MouseEvent) => {
      if (!boxRef.current?.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', onClick);
    return () => document.removeEventListener('mousedown', onClick);
  }, []);

  const grouped = useMemo(
    () => [
      { label: 'Trains', items: results.filter((r) => r.kind === 'train') },
      { label: 'Stations', items: results.filter((r) => r.kind === 'station') },
    ],
    [results],
  );

  const go = (href: string) => {
    setOpen(false);
    setQuery('');
    router.push(href);
  };

  const onKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setOpen(true);
      setActive((i) => Math.min(results.length - 1, i + 1));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActive((i) => Math.max(-1, i - 1));
    } else if (e.key === 'Enter') {
      e.preventDefault();
      if (active >= 0 && results[active]) go(results[active].href);
      else if (trimmed.length >= MIN_CHARS) go(/^\d{4,6}$/.test(trimmed) ? `/trains/${trimmed}` : `/trains?q=${encodeURIComponent(trimmed)}`);
    } else if (e.key === 'Escape') {
      setOpen(false);
    }
  };

  const showPanel = open && trimmed.length >= MIN_CHARS;
  let index = -1;

  return (
    <div className="rv-search" ref={boxRef}>
      <Search size={16} className="rv-search-icon" aria-hidden />
      <input
        type="search"
        role="combobox"
        aria-expanded={showPanel}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={active >= 0 ? `${listId}-${active}` : undefined}
        aria-label="Search trains and stations"
        placeholder="Train number, name or station…"
        value={query}
        maxLength={60}
        onChange={(e) => {
          setQuery(e.target.value);
          setOpen(true);
        }}
        onFocus={() => setOpen(true)}
        onKeyDown={onKeyDown}
      />
      {showPanel && (
        <div className="rv-search-results" id={listId} role="listbox">
          {status === 'loading' && results.length === 0 && (
            <div className="rv-search-item text-muted-rv">
              <Loader2 size={15} className="spin" /> Searching…
            </div>
          )}
          {status === 'error' && <div className="rv-search-item text-danger">{error}</div>}
          {status === 'done' && results.length === 0 && (
            <div className="rv-search-item text-muted-rv">No trains or stations match “{trimmed}”.</div>
          )}
          {grouped.map(
            (group) =>
              group.items.length > 0 && (
                <div key={group.label}>
                  <div className="rv-search-group">{group.label}</div>
                  {group.items.map((r) => {
                    index += 1;
                    const i = index;
                    const Icon = r.kind === 'train' ? TrainFront : Warehouse;
                    return (
                      <a
                        key={r.href}
                        id={`${listId}-${i}`}
                        role="option"
                        aria-selected={i === active}
                        href={r.href}
                        className="rv-search-item"
                        onClick={(e) => {
                          e.preventDefault();
                          go(r.href);
                        }}
                        onMouseEnter={() => setActive(i)}
                      >
                        <Icon size={15} className="flex-shrink-0 text-muted-rv" aria-hidden />
                        <span className="text-truncate">
                          {r.primary}
                          {r.secondary && <span className="d-block small text-faint">{r.secondary}</span>}
                        </span>
                      </a>
                    );
                  })}
                </div>
              ),
          )}
        </div>
      )}
    </div>
  );
}
