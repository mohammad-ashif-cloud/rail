'use client';

import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react';
import { CalendarDays, ChevronDown, ChevronLeft, ChevronRight } from 'lucide-react';
import {
  MAX_JOURNEY_DATE,
  MIN_JOURNEY_DATE,
  MONTHS,
  WEEKDAYS_SHORT,
  addDays,
  addMonths,
  clampDate,
  formatJourneyDate,
  formatLongDate,
  isoDate,
  monthGrid,
  parts,
} from '@/lib/journey/dates';

export interface DatePickerProps {
  /** Selected date, YYYY-MM-DD. */
  value: string;
  onChange: (iso: string) => void;
  /** Today's date on the railway calendar (IST), YYYY-MM-DD. */
  today: string;
  label: string;
  min?: string;
  max?: string;
  /** Optional per-day note, e.g. running days from the current timetable. */
  dayHint?: (iso: string) => 'runs' | 'not-running' | null;
  /** Source of the hints, shown under the calendar. */
  hintSource?: string;
}

const HINT_LABEL = { runs: 'runs on this day', 'not-running': 'not scheduled on this day' } as const;

/**
 * Calendar popover (WAI-ARIA date picker dialog pattern): arrow keys move by day/week, PageUp/PageDown by
 * month (with Shift by year), Home/End to the start/end of the week, Enter selects, Escape closes.
 */
export function DatePicker({ value, onChange, today, label, min = MIN_JOURNEY_DATE, max = MAX_JOURNEY_DATE, dayHint, hintSource }: DatePickerProps) {
  const [open, setOpen] = useState(false);
  const [focused, setFocused] = useState(value);
  const root = useRef<HTMLDivElement>(null);
  const trigger = useRef<HTMLButtonElement>(null);
  const grid = useRef<HTMLTableElement>(null);
  const id = useId();
  const { year, month } = parts(focused);
  const minYear = parts(min).year;
  const maxYear = parts(max).year;

  const openPicker = () => {
    setFocused(value);
    setOpen(true);
  };
  const close = (refocus = true) => {
    setOpen(false);
    if (refocus) trigger.current?.focus();
  };
  const select = (iso: string) => {
    if (iso !== value) onChange(iso); // no request when the date did not change
    close();
  };
  const move = (iso: string) => setFocused(clampDate(iso, min, max));

  // Keep keyboard focus on the focused day while the grid re-renders.
  useEffect(() => {
    if (open) grid.current?.querySelector<HTMLButtonElement>(`[data-iso="${focused}"]`)?.focus();
  }, [open, focused]);

  // Close on a click or tap outside.
  useEffect(() => {
    if (!open) return;
    const onPointer = (e: PointerEvent) => {
      if (!root.current?.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('pointerdown', onPointer);
    return () => document.removeEventListener('pointerdown', onPointer);
  }, [open]);

  const onGridKey = (e: KeyboardEvent) => {
    const { weekday } = parts(focused);
    const keys: Record<string, () => string> = {
      ArrowLeft: () => addDays(focused, -1),
      ArrowRight: () => addDays(focused, 1),
      ArrowUp: () => addDays(focused, -7),
      ArrowDown: () => addDays(focused, 7),
      PageUp: () => addMonths(focused, e.shiftKey ? -12 : -1),
      PageDown: () => addMonths(focused, e.shiftKey ? 12 : 1),
      Home: () => addDays(focused, -weekday),
      End: () => addDays(focused, 6 - weekday),
    };
    const next = keys[e.key];
    if (next) {
      e.preventDefault();
      move(next());
    }
  };

  const years = Array.from({ length: maxYear - minYear + 1 }, (_, i) => minYear + i);

  return (
    <div className="rv-datepicker" ref={root}>
      <button
        ref={trigger}
        type="button"
        className="rv-datepicker-trigger"
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-controls={open ? `${id}-dialog` : undefined}
        aria-label={`${label}: ${formatLongDate(value)}`}
        onClick={() => (open ? close() : openPicker())}
      >
        <CalendarDays size={15} aria-hidden />
        <span className="rv-mono">{formatJourneyDate(value)}</span>
        <ChevronDown size={14} aria-hidden className="rv-datepicker-caret" />
      </button>

      {open && (
        <div
          id={`${id}-dialog`}
          className="rv-datepicker-pop"
          role="dialog"
          aria-modal="false"
          aria-label={label}
          onKeyDown={(e) => {
            if (e.key === 'Escape') {
              e.stopPropagation();
              close();
            }
          }}
        >
          <div className="rv-datepicker-head">
            <button type="button" className="rv-datepicker-nav" aria-label="Previous month" onClick={() => move(addMonths(focused, -1))}>
              <ChevronLeft size={16} aria-hidden />
            </button>
            <label className="visually-hidden" htmlFor={`${id}-month`}>
              Month
            </label>
            <select
              id={`${id}-month`}
              className="form-select form-select-sm"
              value={month}
              onChange={(e) => move(isoDate(year, Number(e.target.value), Math.min(parts(focused).day, 28)))}
            >
              {MONTHS.map((m, i) => (
                <option key={m} value={i}>
                  {m}
                </option>
              ))}
            </select>
            <label className="visually-hidden" htmlFor={`${id}-year`}>
              Year
            </label>
            <select
              id={`${id}-year`}
              className="form-select form-select-sm"
              value={year}
              onChange={(e) => move(addMonths(focused, (Number(e.target.value) - year) * 12))}
            >
              {years.map((y) => (
                <option key={y} value={y}>
                  {y}
                </option>
              ))}
            </select>
            <button type="button" className="rv-datepicker-nav" aria-label="Next month" onClick={() => move(addMonths(focused, 1))}>
              <ChevronRight size={16} aria-hidden />
            </button>
          </div>

          <table className="rv-datepicker-grid" role="grid" aria-label={`${MONTHS[month]} ${year}`} ref={grid} onKeyDown={onGridKey}>
            <thead>
              <tr>
                {WEEKDAYS_SHORT.map((d) => (
                  <th key={d} scope="col" abbr={d}>
                    {d.slice(0, 2)}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {monthGrid(year, month).map((week) => (
                <tr key={week[0].iso}>
                  {week.map(({ iso, inMonth }) => {
                    const disabled = iso < min || iso > max;
                    const hint = dayHint?.(iso) ?? null;
                    return (
                      <td key={iso} role="gridcell" aria-selected={iso === value}>
                        <button
                          type="button"
                          data-iso={iso}
                          className="rv-datepicker-day"
                          data-outside={!inMonth || undefined}
                          data-today={iso === today || undefined}
                          data-selected={iso === value || undefined}
                          data-hint={hint ?? undefined}
                          tabIndex={iso === focused ? 0 : -1}
                          disabled={disabled}
                          aria-label={`${formatLongDate(iso)}${iso === today ? ' (today)' : ''}${hint ? `, ${HINT_LABEL[hint]}` : ''}`}
                          aria-current={iso === today ? 'date' : undefined}
                          onClick={() => select(iso)}
                        >
                          {parts(iso).day}
                        </button>
                      </td>
                    );
                  })}
                </tr>
              ))}
            </tbody>
          </table>

          {dayHint && (
            <p className="rv-datepicker-hint small text-faint mb-0 mt-1">
              <span className="rv-datepicker-dot" aria-hidden /> Runs on this weekday{hintSource ? ` (${hintSource})` : ''}. Other dates can still be
              selected.
            </p>
          )}
          <div className="rv-datepicker-foot">
            <button type="button" className="btn btn-sm btn-rv-ghost" onClick={() => select(today)}>
              Today
            </button>
            <span className="small text-faint">{formatJourneyDate(focused)}</span>
            <button type="button" className="btn btn-sm btn-rv-ghost" onClick={() => close()}>
              Close
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
