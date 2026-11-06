import { create } from 'zustand';
import type { CategoryFilter } from '@/lib/trains/categories';
import { NO_CELL_FILTERS, type CellFilters } from '@/lib/cells/cells';
import type { TrainTooltipData } from '@/components/radar/TrainTooltip';

export interface FocusTarget {
  lat: number;
  lng: number;
  /** Camera distance from the globe centre (3D globe view). */
  distance: number;
  /** Zoom level (map view). */
  zoom: number;
  /** Changes on every request so repeated focus on the same point still animates. */
  nonce: number;
}

export interface HoverInfo {
  kind: 'station' | 'train';
  id: string;
  label: string;
  position: [number, number, number];
  /** Rich train details for the hover card. */
  train?: TrainTooltipData;
}

export type RadarView = 'map' | 'globe';

interface RadarState {
  selectedTrain: string | null;
  selectedStation: string | null;
  hover: HoverInfo | null;
  /** map = MapLibre geographic map (globe at low zoom); globe = the original Three.js globe. */
  view: RadarView;
  /** `cells`: estimated cell locations (map view only), off until the user turns it on. */
  layers: { corridors: boolean; network: boolean; stations: boolean; trains: boolean; cells: boolean };
  cellFilters: CellFilters;
  /** Selected train categories; empty = all trains. */
  categories: CategoryFilter[];
  focus: FocusTarget | null;
  selectTrain: (number: string | null) => void;
  selectStation: (code: string | null) => void;
  setHover: (hover: HoverInfo | null) => void;
  toggleLayer: (layer: keyof RadarState['layers']) => void;
  toggleCategory: (category: CategoryFilter) => void;
  clearCategories: () => void;
  setView: (view: RadarView) => void;
  setCellFilters: (filters: CellFilters) => void;
  focusOn: (lat: number, lng: number, distance?: number, zoom?: number) => void;
}

export const useRadarStore = create<RadarState>((set) => ({
  selectedTrain: null,
  selectedStation: null,
  hover: null,
  view: 'map',
  layers: { corridors: true, network: true, stations: true, trains: true, cells: false },
  cellFilters: NO_CELL_FILTERS,
  categories: [],
  focus: null,
  selectTrain: (selectedTrain) => set({ selectedTrain, selectedStation: null }),
  selectStation: (selectedStation) => set({ selectedStation, selectedTrain: null }),
  setHover: (hover) => set({ hover }),
  toggleLayer: (layer) => set((s) => ({ layers: { ...s.layers, [layer]: !s.layers[layer] } })),
  toggleCategory: (category) =>
    set((s) => ({
      categories: s.categories.includes(category) ? s.categories.filter((c) => c !== category) : [...s.categories, category],
    })),
  clearCategories: () => set({ categories: [] }),
  setView: (view) => set({ view, hover: null }),
  setCellFilters: (cellFilters) => set({ cellFilters }),
  focusOn: (lat, lng, distance = 1.7, zoom = 7) => set({ focus: { lat, lng, distance, zoom, nonce: Date.now() } }),
}));
