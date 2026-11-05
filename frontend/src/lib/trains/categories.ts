import type { LocationType, RadarTrain, TrainCategory, TrainCategoryBasis } from '@/lib/api/types';

/**
 * The one place that defines how train categories and position reliability look.
 * Two separate dimensions: the marker body is coloured by category, the status badge by
 * location type. A category colour never stands in for the position classification.
 */

export interface CategoryStyle {
  label: string;
  /** Short code for compact UI and colour-independent identification. */
  short: string;
  color: string;
}

/** Display order: premium brands first, then the generic classes. */
export const TRAIN_CATEGORIES: readonly TrainCategory[] = [
  'vande_bharat',
  'rajdhani',
  'shatabdi',
  'duronto',
  'garib_rath',
  'sampark_kranti',
  'superfast',
  'express',
  'passenger',
  'other',
  'unknown',
];

export const CATEGORY_STYLES: Record<TrainCategory, CategoryStyle> = {
  vande_bharat: { label: 'Vande Bharat', short: 'VB', color: '#1674D1' },
  rajdhani: { label: 'Rajdhani Express', short: 'RAJ', color: '#DC3545' },
  shatabdi: { label: 'Shatabdi Express', short: 'SHT', color: '#009688' },
  duronto: { label: 'Duronto Express', short: 'DRT', color: '#8E44AD' },
  garib_rath: { label: 'Garib Rath', short: 'GR', color: '#388E3C' },
  sampark_kranti: { label: 'Sampark Kranti', short: 'SK', color: '#E68A00' },
  superfast: { label: 'Superfast Express', short: 'SF', color: '#00A6C7' },
  express: { label: 'Express / Mail', short: 'EXP', color: '#64748B' },
  passenger: { label: 'Passenger / MEMU / DEMU', short: 'PAS', color: '#94A3B8' },
  other: { label: 'Other service', short: 'OTH', color: '#A1A1AA' },
  unknown: { label: 'Unknown category', short: '?', color: '#A1A1AA' },
};

export const CATEGORY_BASIS_LABELS: Record<TrainCategoryBasis, string> = {
  dataset_type: 'From the train type code in the open timetable dataset',
  train_name: 'From the official service name (no usable type code)',
  none: 'No reliable category metadata for this train',
};

/** Position reliability: the badge colour and a shape that does not rely on colour. */
export const LOCATION_COLORS: Record<LocationType, string> = {
  reported: '#34d399',
  estimated: '#fbbf24',
  scheduled: '#a78bfa',
  unknown: '#64748b',
};

export type LocationSymbol = 'solid' | 'half' | 'clock' | 'question';

export const LOCATION_SYMBOLS: Record<LocationType, LocationSymbol> = {
  reported: 'solid',
  estimated: 'half',
  scheduled: 'clock',
  unknown: 'question',
};

export const LOCATION_LEGEND: Record<LocationType, string> = {
  reported: 'Reported by provider',
  estimated: 'Estimated from report',
  scheduled: 'Timetable projection',
  unknown: 'Position unknown',
};

const KNOWN = new Set<string>(TRAIN_CATEGORIES);

/** The train's category; anything missing or unrecognised is "unknown", never guessed. */
export function categoryOf(train: Pick<RadarTrain, 'category'>): TrainCategory {
  return train.category && KNOWN.has(train.category) ? train.category : 'unknown';
}

/** Filter keys: the user-facing list merges "other" and "unknown" into one choice. */
export type CategoryFilter = Exclude<TrainCategory, 'other' | 'unknown'> | 'other_unknown';

export interface CategoryFilterOption {
  key: CategoryFilter;
  label: string;
  color: string;
  categories: readonly TrainCategory[];
}

const FILTER_LABELS: Record<CategoryFilter, string> = {
  vande_bharat: 'Vande Bharat',
  rajdhani: 'Rajdhani',
  shatabdi: 'Shatabdi',
  duronto: 'Duronto',
  garib_rath: 'Garib Rath',
  sampark_kranti: 'Sampark Kranti',
  superfast: 'Superfast',
  express: 'Express',
  passenger: 'Passenger',
  other_unknown: 'Other / Unknown',
};

export const CATEGORY_FILTERS: readonly CategoryFilterOption[] = [
  ...TRAIN_CATEGORIES.filter((c): c is Exclude<TrainCategory, 'other' | 'unknown'> => c !== 'other' && c !== 'unknown').map(
    (c) => ({ key: c, label: FILTER_LABELS[c], color: CATEGORY_STYLES[c].color, categories: [c] }),
  ),
  { key: 'other_unknown', label: FILTER_LABELS.other_unknown, color: CATEGORY_STYLES.unknown.color, categories: ['other', 'unknown'] },
];

export function filterKeyOf(category: TrainCategory): CategoryFilter {
  return category === 'other' || category === 'unknown' ? 'other_unknown' : category;
}

/** Actual counts per filter in the given trains (zero when absent; never estimated). */
export function countByFilter(trains: readonly RadarTrain[]): Record<CategoryFilter, number> {
  const counts = Object.fromEntries(CATEGORY_FILTERS.map((f) => [f.key, 0])) as Record<CategoryFilter, number>;
  for (const t of trains) counts[filterKeyOf(categoryOf(t))]++;
  return counts;
}

/** An empty selection means "all trains". */
export function filterTrains<T extends RadarTrain>(trains: readonly T[], selected: readonly CategoryFilter[]): T[] {
  if (selected.length === 0) return [...trains];
  const wanted = new Set(selected);
  return trains.filter((t) => wanted.has(filterKeyOf(categoryOf(t))));
}
