import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Cell } from './cells';

const scan = vi.fn();
let native = true;
vi.mock('@capacitor/core', () => ({ registerPlugin: () => ({ scan: () => scan() }) }));
vi.mock('./platform', () => ({ isNativeApp: () => native }));

const { scanCells, MAX_CELLS } = await import('./cells');

const cell = (cid: number, registered = false): Cell => ({ radio: 'lte', mcc: 999, mnc: 99, area: 9001, cid, registered });

describe('scanCells', () => {
  beforeEach(() => {
    scan.mockReset();
    native = true;
  });

  it('returns nothing in a browser without asking the plugin', async () => {
    native = false;
    expect(await scanCells()).toEqual([]);
    expect(scan).not.toHaveBeenCalled();
  });

  it('puts the connected cell first and keeps at most the server limit', async () => {
    scan.mockResolvedValue({ cells: [...Array.from({ length: 15 }, (_, i) => cell(i)), cell(99, true)] });
    const cells = await scanCells();
    expect(cells).toHaveLength(MAX_CELLS);
    expect(cells[0]).toMatchObject({ cid: 99, registered: true });
  });

  it('treats a plugin failure (e.g. an older app build) as no cells', async () => {
    scan.mockRejectedValue(new Error('"CellInfo" plugin is not implemented on android'));
    expect(await scanCells()).toEqual([]);
  });
});
