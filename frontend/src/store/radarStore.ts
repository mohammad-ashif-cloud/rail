import { create } from 'zustand';

export interface FocusTarget {
  lat: number;
  lng: number;
  /** Camera distance from the globe centre. */
  distance: number;
  /** Changes on every request so repeated focus on the same point still animates. */
  nonce: number;
}

export interface HoverInfo {
  kind: 'station' | 'train';
  id: string;
  label: string;
  position: [number, number, number];
}

interface RadarState {
  selectedTrain: string | null;
  selectedStation: string | null;
  hover: HoverInfo | null;
  layers: { network: boolean; stations: boolean; trains: boolean };
  trainType: string;
  focus: FocusTarget | null;
  selectTrain: (number: string | null) => void;
  selectStation: (code: string | null) => void;
  setHover: (hover: HoverInfo | null) => void;
  toggleLayer: (layer: keyof RadarState['layers']) => void;
  setTrainType: (type: string) => void;
  focusOn: (lat: number, lng: number, distance?: number) => void;
}

export const useRadarStore = create<RadarState>((set) => ({
  selectedTrain: null,
  selectedStation: null,
  hover: null,
  layers: { network: true, stations: true, trains: true },
  trainType: '',
  focus: null,
  selectTrain: (selectedTrain) => set({ selectedTrain, selectedStation: null }),
  selectStation: (selectedStation) => set({ selectedStation, selectedTrain: null }),
  setHover: (hover) => set({ hover }),
  toggleLayer: (layer) => set((s) => ({ layers: { ...s.layers, [layer]: !s.layers[layer] } })),
  setTrainType: (trainType) => set({ trainType }),
  focusOn: (lat, lng, distance = 1.7) => set({ focus: { lat, lng, distance, nonce: Date.now() } }),
}));
