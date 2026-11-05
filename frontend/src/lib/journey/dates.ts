/**
 * Calendar maths on journey dates (YYYY-MM-DD strings on the railway calendar, IST).
 * Dates are handled as UTC midnights so the visitor's own time zone never shifts a day.
 */

/** Same fixed range the API accepts (JourneyDateRequest); no window based on the current date. */
export const MIN_JOURNEY_DATE = '2000-01-01';
export const MAX_JOURNEY_DATE = '2099-12-31';

const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
export const MONTHS = [
  'January',
  'February',
  'March',
  'April',
  'May',
  'June',
  'July',
  'August',
  'September',
  'October',
  'November',
  'December',
];
export const WEEKDAYS_SHORT = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

const ISO = /^(\d{4})-(\d{2})-(\d{2})$/;

export function isIsoDate(value: string): boolean {
  const m = ISO.exec(value);
  if (!m) return false;
  const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
  return d.getUTCFullYear() === +m[1] && d.getUTCMonth() === +m[2] - 1 && d.getUTCDate() === +m[3];
}

function toDate(iso: string): Date {
  const [y, m, d] = iso.split('-').map(Number);
  return new Date(Date.UTC(y, m - 1, d));
}

function fromDate(date: Date): string {
  return date.toISOString().slice(0, 10);
}

export function isoDate(year: number, month: number, day: number): string {
  return fromDate(new Date(Date.UTC(year, month, day)));
}

export function parts(iso: string): { year: number; month: number; day: number; weekday: number } {
  const d = toDate(iso);
  return { year: d.getUTCFullYear(), month: d.getUTCMonth(), day: d.getUTCDate(), weekday: d.getUTCDay() };
}

export function addDays(iso: string, days: number): string {
  const d = toDate(iso);
  d.setUTCDate(d.getUTCDate() + days);
  return fromDate(d);
}

/** Same day of month `months` later, clamped to the month's length (31 Jan + 1 month = 28/29 Feb). */
export function addMonths(iso: string, months: number): string {
  const { year, month, day } = parts(iso);
  const last = new Date(Date.UTC(year, month + months + 1, 0)).getUTCDate();
  return isoDate(year, month + months, Math.min(day, last));
}

export function clampDate(iso: string, min = MIN_JOURNEY_DATE, max = MAX_JOURNEY_DATE): string {
  return iso < min ? min : iso > max ? max : iso;
}

/** Whole days from `from` to `to` (both YYYY-MM-DD). */
export function daysBetween(from: string, to: string): number {
  return Math.round((toDate(to).getTime() - toDate(from).getTime()) / 86_400_000);
}

/** "02 Nov 2026" */
export function formatJourneyDate(iso: string): string {
  const { year, month, day } = parts(iso);
  return `${String(day).padStart(2, '0')} ${MONTHS_SHORT[month]} ${year}`;
}

/** "Monday, 2 November 2026", for screen readers. */
export function formatLongDate(iso: string): string {
  const { year, month, day, weekday } = parts(iso);
  return `${WEEKDAYS[weekday]}, ${day} ${MONTHS[month]} ${year}`;
}

/**
 * The 6 × 7 day grid shown for a month, weeks starting on Sunday. Days of the neighbouring months fill
 * the first and last rows (and stay selectable).
 */
export function monthGrid(year: number, month: number): { iso: string; inMonth: boolean }[][] {
  const first = isoDate(year, month, 1);
  const start = addDays(first, -parts(first).weekday);
  const weeks: { iso: string; inMonth: boolean }[][] = [];
  for (let w = 0; w < 6; w++) {
    const week: { iso: string; inMonth: boolean }[] = [];
    for (let d = 0; d < 7; d++) {
      const iso = addDays(start, w * 7 + d);
      week.push({ iso, inMonth: parts(iso).month === month });
    }
    weeks.push(week);
  }
  return weeks;
}

/** Past / today / future relative to today's railway date. */
export function relativeDay(iso: string, today: string): 'past' | 'today' | 'future' {
  return iso < today ? 'past' : iso > today ? 'future' : 'today';
}
