import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Map as MapLibreMap } from 'maplibre-gl';
import { NO_CELL_FILTERS, cellsGeoJSON, filterParams } from '@/lib/cells/cells';
import { FakeMap } from '@/test/fakeMap';
import { cellFixture, cellsResponse, coarseCellFixture } from '@/test/cellFixtures';
import { CellDetails, CellStack } from './CellDetails';
import { CELL_SOURCE } from './cellLayers';
import { useCellLayer } from './useCellLayer';

const get = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api/client', () => ({ api: { get } }));

function Harness({ map }: { map: FakeMap }) {
  const layer = useCellLayer(map as unknown as MapLibreMap, { enabled: true, filters: NO_CELL_FILTERS });
  return (
    <>
      {layer.stack && <CellStack cells={layer.stack} onPick={layer.select} onClose={layer.clearStack} />}
      {layer.selected && <CellDetails cell={layer.selected} />}
    </>
  );
}

beforeEach(() => get.mockReset());

describe('API-collected cells', () => {
  it('show their source, a coarse-precision warning and the retrieval time, never a tower site', () => {
    render(<CellDetails cell={coarseCellFixture({ cell_id: 912345 })} />);
    const details = screen.getByLabelText('Cell 912345');

    expect(details).toHaveTextContent('Area search');
    expect(screen.getByRole('note')).toHaveTextContent('rounded to about 1 km');
    expect(screen.getByRole('note')).toHaveTextContent('not a tower site');
    expect(details).toHaveTextContent('Approximate location (rounded)28.63, 77.22 (± about 557 m)');
    expect(details).toHaveTextContent('Last seen by the databaseNot provided for this record');
    expect(details).toHaveTextContent('Retrieved6 Nov 2026, 06:00 pm IST');
    expect(details).toHaveTextContent('MCC 404 · MNC 99');
    expect(details).toHaveTextContent('Estimated rangeabout 1.0 km (approximate)');
    expect(details).toHaveTextContent('Supporting measurements1');
    // The coordinate rounding is separate from the radio range.
    expect(details.textContent).not.toMatch(/\bGPS\b|tower site at|exact/i);
  });

  it('keeps export records free of the coarse warning', () => {
    render(<CellDetails cell={cellFixture()} />);

    expect(screen.queryByRole('note')).not.toBeInTheDocument();
    expect(screen.getByLabelText('Cell 900001')).toHaveTextContent('Bulk export');
    expect(screen.getByLabelText('Cell 900001')).not.toHaveTextContent('Retrieved');
  });

  it('are drawn as hollow rings on the map (flagged coarse in the feature)', () => {
    const fc = cellsGeoJSON([coarseCellFixture({ id: 1 }), cellFixture({ id: 2 })]);
    expect(fc.features.map((f) => f.properties?.coarse)).toEqual([true, false]);
    expect(fc.features[0].geometry.coordinates).toEqual([77.22, 28.63]); // as stored, no offset added
  });

  it('send source and region filters to the API', () => {
    expect(filterParams({ ...NO_CELL_FILTERS, sources: ['area_api', 'cell_api'], region: 'delhi-ncr' })).toEqual({
      acquisition: 'area_api,cell_api',
      region: 'delhi-ncr',
    });
  });

  it('let the user pick between cells that share one rounded point', async () => {
    const a = coarseCellFixture({ id: 1, cell_id: 911111, radio_type: 'GSM' });
    const b = coarseCellFixture({ id: 2, cell_id: 922222 });
    get.mockResolvedValue({ data: cellsResponse([a, b]) });
    const map = new FakeMap();
    render(<Harness map={map} />);
    await waitFor(() => expect(map.sources[CELL_SOURCE].setData).toHaveBeenCalled());

    const at = (id: number) => ({ layer: { id: 'rv-cells' }, properties: { id }, geometry: { type: 'Point', coordinates: [77.22, 28.63] } });
    map.rendered = { 'rv-cells': [at(1), at(2)] };
    await act(async () => map.emit('click', { point: { x: 5, y: 5 } }));

    expect(screen.getByLabelText('Cells at this point')).toHaveTextContent('2 cells at this point');
    expect(screen.getByText(/share one approximate point/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /922222/ }));
    expect(screen.queryByLabelText('Cells at this point')).not.toBeInTheDocument();
    expect(screen.getByLabelText('Cell 922222')).toHaveTextContent('Area search');
  });
});
