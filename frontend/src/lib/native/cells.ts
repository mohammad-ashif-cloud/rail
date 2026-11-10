'use client';

import { registerPlugin } from '@capacitor/core';
import { isNativeApp } from './platform';

/**
 * Mobile network cells the phone sees (Android app only: browsers and iOS do not expose them). Native side:
 * CellInfoPlugin.java in the Android project, whose build setup was removed (docs/android-app.md); without it
 * `scanCells()` returns no cells.
 */

export type Cell = { radio: 'gsm' | 'wcdma' | 'lte' | 'nr'; mcc: number; mnc: number; area: number; cid: number; registered: boolean };

type CellInfoPlugin = { scan(): Promise<{ cells: Cell[] }> };

const CellInfo = registerPlugin<CellInfoPlugin>('CellInfo');

/** The server accepts at most this many; the cell the phone is connected to comes first. */
export const MAX_CELLS = 12;

/** Never throws: no cells is a normal answer (website, no permission, no SIM, older app build). */
export async function scanCells(): Promise<Cell[]> {
  if (!isNativeApp()) return [];
  try {
    const { cells } = await CellInfo.scan();
    return [...cells].sort((a, b) => Number(b.registered) - Number(a.registered)).slice(0, MAX_CELLS);
  } catch {
    return [];
  }
}
