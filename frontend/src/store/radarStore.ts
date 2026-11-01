import { create } from 'zustand';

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
}

export type RadarView = 'map' | 'globe';

interface RadarState {
  selectedTrain: string | null;
  selectedStation: string | null;
  hover: HoverInfo | null;
  /** map = MapLibre geographic map (globe at low zoom); globe = the original Three.js globe. */
  view: RadarView;
  layers: { corridors: boolean; network: boolean; stations: boolean; trains: boolean };
  trainType: string;
  focus: FocusTarget | null;
  selectTrain: (number: string | null) => void;
  selectStation: (code: string | null) => void;
  setHover: (hover: HoverInfo | null) => void;
  toggleLayer: (layer: keyof RadarState['layers']) => void;
  setTrainType: (type: string) => void;
  setView: (view: RadarView) => void;
  focusOn: (lat: number, lng: number, distance?: number, zoom?: number) => void;
}

export const useRadarStore = create<RadarState>((set) => ({
  selectedTrain: null,
  selectedStation: null,
  hover: null,
  view: 'map',
  layers: { corridors: true, network: true, stations: true, trains: true },
  trainType: '',
  focus: null,
  selectTrain: (selectedTrain) => set({ selectedTrain, selectedStation: null }),
  selectStation: (selectedStation) => set({ selectedStation, selectedTrain: null }),
  setHover: (hover) => set({ hover }),
  toggleLayer: (layer) => set((s) => ({ layers: { ...s.layers, [layer]: !s.layers[layer] } })),
  setTrainType: (trainType) => set({ trainType }),
  setView: (view) => set({ view, hover: null }),
  focusOn: (lat, lng, distance = 1.7, zoom = 7) => set({ focus: { lat, lng, distance, zoom, nonce: Date.now() } }),
}));
