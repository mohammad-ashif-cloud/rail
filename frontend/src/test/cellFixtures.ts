import type { CellAttribution, CellLocation, CellLocationsResponse } from '@/lib/api/types';

/** Obviously fake cells: MNC 99, cell ids starting with 9. */
export function cellFixture(overrides: Partial<CellLocation> = {}): CellLocation {
  return {
    id: 1,
    radio_type: 'LTE',
    mcc: 404,
    mnc: 99,
    operator: null,
    area_code: 9001,
    area_code_type: 'TAC',
    cell_id: 900001,
    unit: 7,
    unit_type: 'PCI',
    latitude: 28.6139,
    longitude: 77.209,
    location_basis: 'estimated',
    acquisition_method: 'export',
    coordinate_precision: 'export_as_delivered',
    coordinate_decimals: null,
    coordinate_uncertainty_m: null,
    precision_note: null,
    estimated_range_m: 1200,
    sample_count: 15,
    quality: 'medium',
    source: 'opencellid',
    region_code: 'delhi-ncr',
    source_created_at: '2024-01-01T00:00:00Z',
    source_updated_at: '2026-10-30T00:00:00Z',
    source_retrieved_at: null,
    ...overrides,
  };
}

/** A cell collected by area search: coordinates rounded to 2 decimals, no source timestamps. */
export function coarseCellFixture(overrides: Partial<CellLocation> = {}): CellLocation {
  return cellFixture({
    latitude: 28.63,
    longitude: 77.22,
    acquisition_method: 'area_api',
    coordinate_precision: 'coarse_api_estimate',
    coordinate_decimals: 2,
    coordinate_uncertainty_m: 557,
    precision_note: 'Coordinates rounded to 2 decimal places by the source (about 1 km grid). Approximate area, not a tower site.',
    unit: null,
    unit_type: null,
    sample_count: 1,
    estimated_range_m: 1000,
    quality: 'low',
    source_created_at: null,
    source_updated_at: null,
    source_retrieved_at: '2026-11-06T12:30:00Z',
    ...overrides,
  });
}

export const TEST_ATTRIBUTION: CellAttribution = {
  text: 'Cell tower data from OpenCellID, licensed under CC BY-SA 4.0.',
  source_url: 'https://opencellid.org',
  licence: 'CC BY-SA 4.0',
  licence_url: 'https://creativecommons.org/licenses/by-sa/4.0/',
  modifications: 'Test modifications note.',
};

export function cellsResponse(cells: CellLocation[], truncated = false): CellLocationsResponse {
  return {
    data: cells,
    meta: { source: 'opencellid', count: cells.length, truncated, generated_at: '2026-11-06T00:00:00Z', notice: 'Test notice', attribution: TEST_ATTRIBUTION },
  };
}
