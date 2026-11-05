import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vitest';
import type { RadarTrain, RadarTrainsResponse } from '@/lib/api/types';
import { useRadarStore } from '@/store/radarStore';
import { CategoryFilters } from './CategoryFilters';
import { RadarPanel } from './RadarPanel';
import { TrainTooltip } from './TrainTooltip';

function train(number: string, extra: Partial<RadarTrain> = {}): RadarTrain {
  return {
    train_number: number,
    name: `Test Express ${number}`,
    train_type: null,
    category: 'unknown',
    category_basis: 'none',
    journey_date: '2026-11-02',
    running_status: 'running',
    latitude: 20,
    longitude: 75,
    location_type: 'estimated',
    delay_minutes: null,
    speed_kmh: null,
    next_station_code: null,
    next_station_name: null,
    next_scheduled_arrival: null,
    next_expected_arrival: null,
    provider_key: 'railradar',
    provider_name: 'Test Provider',
    is_demo: false,
    last_reported_at: '2026-11-02T10:00:00+05:30',
    freshness: { state: 'fresh', age_seconds: 60 },
    ...extra,
  };
}

const trains = [
  train('90001', { category: 'rajdhani', category_basis: 'dataset_type' }),
  train('90002', { category: 'rajdhani', category_basis: 'dataset_type' }),
  train('90003', { category: 'superfast', category_basis: 'dataset_type' }),
  train('90004'),
];

beforeEach(() => {
  useRadarStore.setState({ categories: [], selectedTrain: null, selectedStation: null });
});

describe('category filters', () => {
  it('shows actual counts and flags empty categories', () => {
    render(<CategoryFilters trains={trains} />);
    const chip = (name: RegExp) => screen.getByRole('button', { name });
    expect(within(chip(/^all trains/i)).getByText('4')).toBeInTheDocument();
    expect(within(chip(/^rajdhani/i)).getByText('2')).toBeInTheDocument();
    expect(within(chip(/^other \/ unknown/i)).getByText('1')).toBeInTheDocument();
    expect(chip(/^vande bharat/i)).toHaveAttribute('data-empty', 'true');
    expect(chip(/^all trains/i)).toHaveAttribute('aria-pressed', 'true');
  });

  it('selects several categories and clears them', () => {
    render(<CategoryFilters trains={trains} />);
    fireEvent.click(screen.getByRole('button', { name: /^rajdhani/i }));
    fireEvent.click(screen.getByRole('button', { name: /^superfast/i }));
    expect(useRadarStore.getState().categories).toEqual(['rajdhani', 'superfast']);
    expect(screen.getByRole('button', { name: /^rajdhani/i })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: /^all trains/i })).toHaveAttribute('aria-pressed', 'false');

    fireEvent.click(screen.getByRole('button', { name: /^rajdhani/i }));
    expect(useRadarStore.getState().categories).toEqual(['superfast']);

    fireEvent.click(screen.getByRole('button', { name: /clear \(1\)/i }));
    expect(useRadarStore.getState().categories).toEqual([]);
  });
});

describe('train hover card', () => {
  it('shows number, name, category and position type without speed or delay', () => {
    const { container } = render(<TrainTooltip number="90001" name="Test Rajdhani" category="rajdhani" location="scheduled" demo />);
    expect(screen.getByText('90001')).toBeInTheDocument();
    expect(screen.getByText('Test Rajdhani')).toBeInTheDocument();
    expect(screen.getByText('Rajdhani Express')).toBeInTheDocument();
    expect(screen.getByText('Timetable projection')).toBeInTheDocument();
    expect(screen.getByText('DEMO')).toBeInTheDocument();
    expect(container.textContent).not.toMatch(/km\/h|delay|gps/i);
  });
});

describe('selected train panel', () => {
  const load = (data: RadarTrain[]) => ({
    data: {
      data,
      meta: { count: data.length, has_demo_data: false, live_provider_available: true, window_minutes: 180, generated_at: '' },
    } satisfies RadarTrainsResponse,
    error: null,
    loading: false,
  });
  const idle = { data: null, error: null, loading: false };

  function renderPanel(list: RadarTrain[], visible = list) {
    return render(
      <RadarPanel overview={idle} network={idle} trains={load(list)} visible={visible} refreshedAt={null} route={null} webgl />,
    );
  }

  it('shows category, data kind and only the times the provider reported', () => {
    const selected = train('90005', {
      category: 'duronto',
      category_basis: 'dataset_type',
      next_station_code: 'TNXT',
      next_station_name: 'Test Next',
      next_scheduled_arrival: '2026-11-02T11:00:00+05:30',
    });
    useRadarStore.setState({ selectedTrain: '90005' });
    renderPanel([selected]);
    const card = screen.getByRole('region', { name: 'Selected train' });
    expect(within(card).getByText('Duronto Express')).toBeInTheDocument();
    expect(within(card).getByText('Test Next (TNXT)')).toBeInTheDocument();
    expect(within(card).getByText('Scheduled')).toBeInTheDocument();
    // No delay reported: no expected time, and speed stays "Not reported".
    expect(within(card).queryByText('Expected')).toBeNull();
    expect(within(card).getByText('Speed').nextElementSibling).toHaveTextContent('Not reported');
    expect(within(card).getByText('Live running data')).toBeInTheDocument();
    // The kind of data is shown, never who supplied it.
    expect(within(card).queryByText('Test Provider')).not.toBeInTheDocument();
    expect(within(card).getByText(/train type code/i)).toBeInTheDocument();
  });

  it('labels missing metadata as unknown and notes when the filter hides the train', () => {
    const selected = train('90006', { category: undefined, category_basis: undefined });
    useRadarStore.setState({ selectedTrain: '90006' });
    renderPanel([selected, trains[0]], [trains[0]]);
    const card = screen.getByRole('region', { name: 'Selected train' });
    expect(within(card).getByText('Unknown category')).toBeInTheDocument();
    expect(within(card).getByText(/no reliable category metadata/i)).toBeInTheDocument();
    expect(within(card).getByText(/hidden on the map by the category filter/i)).toBeInTheDocument();
    expect(screen.getByText('Tracked journeys (1 of 2)')).toBeInTheDocument();
  });
});
