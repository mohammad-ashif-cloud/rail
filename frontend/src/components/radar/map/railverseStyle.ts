import type { ExpressionSpecification, LayerSpecification, StyleSpecification } from '@maplibre/maplibre-gl-style-spec';
import { MAP_ATTRIBUTION, MAP_FONT, MAP_GLYPHS_URL, MAP_TILES_URL } from '@/lib/map/config';

/** Basemap source id. Overlay layers are added on top by MapView. */
export const BASE_SOURCE = 'openmaptiles';

/** Layers drawn from OpenStreetMap railway track geometry (the "rail corridors" map layer). */
export const CORRIDOR_LAYERS = ['base-rail-service', 'base-rail-transit', 'base-rail-main'] as const;

export const MAP_COLORS = {
  background: '#050a16',
  water: '#0a1a2e',
  waterway: '#0d2238',
  wood: '#08121f',
  residential: '#0b1526',
  road: '#18253d',
  roadMajor: '#1f2f4c',
  stateBoundary: '#3a557f',
  countryBoundary: '#5b7bb0',
  india: '#7dd3fc',
  rail: '#22d3ee',
  railMinor: '#0e7490',
  label: '#c7d2e3',
  labelFaint: '#6a7c9a',
  halo: 'rgba(5, 10, 22, 0.9)',
} as const;

const name: ExpressionSpecification = ['coalesce', ['get', 'name_en'], ['get', 'name:latin'], ['get', 'name']];
const lines: ExpressionSpecification = ['match', ['geometry-type'], ['LineString', 'MultiLineString'], true, false];
const polygons: ExpressionSpecification = ['match', ['geometry-type'], ['Polygon', 'MultiPolygon'], true, false];
const points: ExpressionSpecification = ['match', ['geometry-type'], ['Point', 'MultiPoint'], true, false];

/**
 * Boundaries from OpenStreetMap follow the situation on the ground and mark disputed lines.
 * Disputed and claimed country lines are hidden; MapView draws India's boundary from the Natural Earth
 * India point-of-view outline instead (public/geo/india.json).
 */
const undisputed: ExpressionSpecification = ['all', ['!=', ['get', 'disputed'], 1], ['!=', ['get', 'maritime'], 1]];

function layers(): LayerSpecification[] {
  return [
    { id: 'base-background', type: 'background', paint: { 'background-color': MAP_COLORS.background } },
    {
      id: 'base-water',
      type: 'fill',
      source: BASE_SOURCE,
      'source-layer': 'water',
      filter: ['all', polygons, ['!=', ['get', 'brunnel'], 'tunnel']],
      paint: { 'fill-color': MAP_COLORS.water, 'fill-antialias': false },
    },
    {
      id: 'base-landcover-wood',
      type: 'fill',
      source: BASE_SOURCE,
      'source-layer': 'landcover',
      minzoom: 6,
      filter: ['all', polygons, ['==', ['get', 'class'], 'wood']],
      paint: { 'fill-color': MAP_COLORS.wood, 'fill-opacity': 0.6 },
    },
    {
      id: 'base-landuse-residential',
      type: 'fill',
      source: BASE_SOURCE,
      'source-layer': 'landuse',
      minzoom: 8,
      filter: ['all', polygons, ['==', ['get', 'class'], 'residential']],
      paint: { 'fill-color': MAP_COLORS.residential, 'fill-opacity': ['interpolate', ['linear'], ['zoom'], 8, 0.3, 12, 0.8] },
    },
    {
      id: 'base-waterway',
      type: 'line',
      source: BASE_SOURCE,
      'source-layer': 'waterway',
      minzoom: 6,
      filter: lines,
      paint: { 'line-color': MAP_COLORS.waterway, 'line-width': ['interpolate', ['linear'], ['zoom'], 6, 0.5, 12, 1.6] },
    },
    {
      id: 'base-road-minor',
      type: 'line',
      source: BASE_SOURCE,
      'source-layer': 'transportation',
      minzoom: 10,
      filter: ['all', lines, ['match', ['get', 'class'], ['secondary', 'tertiary', 'minor'], true, false]],
      layout: { 'line-cap': 'round', 'line-join': 'round' },
      paint: { 'line-color': MAP_COLORS.road, 'line-width': ['interpolate', ['linear'], ['zoom'], 10, 0.5, 14, 2] },
    },
    {
      id: 'base-road-major',
      type: 'line',
      source: BASE_SOURCE,
      'source-layer': 'transportation',
      minzoom: 5,
      filter: ['all', lines, ['match', ['get', 'class'], ['motorway', 'trunk', 'primary'], true, false]],
      layout: { 'line-cap': 'round', 'line-join': 'round' },
      paint: {
        'line-color': MAP_COLORS.roadMajor,
        'line-width': ['interpolate', ['linear'], ['zoom'], 5, 0.4, 10, 1.4, 14, 3],
        'line-opacity': ['interpolate', ['linear'], ['zoom'], 5, 0.5, 9, 0.9],
      },
    },
    {
      id: 'base-rail-service',
      type: 'line',
      source: BASE_SOURCE,
      'source-layer': 'transportation',
      minzoom: 11,
      filter: ['all', lines, ['==', ['get', 'class'], 'rail'], ['has', 'service']],
      paint: { 'line-color': MAP_COLORS.railMinor, 'line-width': ['interpolate', ['linear'], ['zoom'], 11, 0.6, 14, 1.4] },
    },
    {
      id: 'base-rail-transit',
      type: 'line',
      source: BASE_SOURCE,
      'source-layer': 'transportation',
      minzoom: 10,
      filter: ['all', lines, ['==', ['get', 'class'], 'transit'], ['!=', ['get', 'brunnel'], 'tunnel']],
      paint: {
        'line-color': MAP_COLORS.railMinor,
        'line-width': ['interpolate', ['linear'], ['zoom'], 10, 0.8, 14, 1.8],
        'line-dasharray': [3, 2],
      },
    },
    {
      id: 'base-rail-main',
      type: 'line',
      source: BASE_SOURCE,
      'source-layer': 'transportation',
      filter: ['all', lines, ['==', ['get', 'class'], 'rail'], ['!', ['has', 'service']]],
      layout: { 'line-join': 'round' },
      paint: {
        'line-color': MAP_COLORS.rail,
        'line-width': ['interpolate', ['linear'], ['zoom'], 4, 0.6, 7, 1.1, 10, 1.8, 14, 3],
        'line-opacity': ['interpolate', ['linear'], ['zoom'], 4, 0.55, 8, 0.85],
      },
    },
    {
      id: 'base-boundary-state',
      type: 'line',
      source: BASE_SOURCE,
      'source-layer': 'boundary',
      minzoom: 3,
      filter: ['all', ['==', ['get', 'admin_level'], 4], undisputed],
      layout: { 'line-join': 'round' },
      paint: {
        'line-color': MAP_COLORS.stateBoundary,
        'line-width': ['interpolate', ['linear'], ['zoom'], 3, 0.5, 8, 1.2],
        'line-dasharray': [3, 2],
        'line-opacity': 0.8,
      },
    },
    {
      id: 'base-boundary-country',
      type: 'line',
      source: BASE_SOURCE,
      'source-layer': 'boundary',
      filter: ['all', ['==', ['get', 'admin_level'], 2], undisputed, ['!', ['has', 'claimed_by']]],
      layout: { 'line-join': 'round' },
      paint: { 'line-color': MAP_COLORS.countryBoundary, 'line-width': ['interpolate', ['linear'], ['zoom'], 2, 0.6, 8, 1.4] },
    },
    {
      id: 'base-label-state',
      type: 'symbol',
      source: BASE_SOURCE,
      'source-layer': 'place',
      minzoom: 4,
      maxzoom: 8,
      filter: ['all', points, ['==', ['get', 'class'], 'state']],
      layout: {
        'text-field': name,
        'text-font': MAP_FONT,
        'text-size': ['interpolate', ['linear'], ['zoom'], 4, 9, 7, 12],
        'text-transform': 'uppercase',
        'text-letter-spacing': 0.12,
        'text-max-width': 8,
      },
      paint: { 'text-color': MAP_COLORS.labelFaint, 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1 },
    },
    {
      id: 'base-label-country',
      type: 'symbol',
      source: BASE_SOURCE,
      'source-layer': 'place',
      maxzoom: 6,
      filter: ['all', points, ['==', ['get', 'class'], 'country']],
      layout: { 'text-field': name, 'text-font': MAP_FONT, 'text-size': 11, 'text-transform': 'uppercase', 'text-letter-spacing': 0.15 },
      paint: { 'text-color': MAP_COLORS.labelFaint, 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1 },
    },
    {
      id: 'base-label-town',
      type: 'symbol',
      source: BASE_SOURCE,
      'source-layer': 'place',
      minzoom: 8,
      filter: ['all', points, ['==', ['get', 'class'], 'town']],
      layout: { 'text-field': name, 'text-font': MAP_FONT, 'text-size': 11 },
      paint: { 'text-color': MAP_COLORS.labelFaint, 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1 },
    },
    {
      id: 'base-label-city',
      type: 'symbol',
      source: BASE_SOURCE,
      'source-layer': 'place',
      minzoom: 3,
      filter: [
        'all',
        points,
        ['==', ['get', 'class'], 'city'],
        // Big cities first; smaller ones as the map zooms in.
        ['step', ['zoom'], ['<=', ['get', 'rank'], 3], 5, ['<=', ['get', 'rank'], 6], 7, true],
      ],
      layout: {
        'text-field': name,
        'text-font': MAP_FONT,
        'text-size': ['interpolate', ['linear'], ['zoom'], 3, 10, 8, 14],
        'symbol-sort-key': ['get', 'rank'],
      },
      paint: { 'text-color': MAP_COLORS.label, 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1.2 },
    },
  ];
}

export function railverseStyle(): StyleSpecification {
  return {
    version: 8,
    name: 'RailVerse dark',
    projection: { type: 'globe' },
    sky: {
      'sky-color': '#0a1830',
      'horizon-color': '#12305a',
      'atmosphere-blend': ['interpolate', ['linear'], ['zoom'], 0, 1, 5, 1, 7, 0],
    },
    glyphs: MAP_GLYPHS_URL,
    sources: {
      [BASE_SOURCE]: { type: 'vector', url: MAP_TILES_URL, attribution: MAP_ATTRIBUTION },
    },
    layers: layers(),
  };
}
