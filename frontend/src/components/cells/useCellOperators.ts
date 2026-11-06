'use client';

import { useEffect, useState } from 'react';
import { api } from '@/lib/api/client';
import type { CellOperator } from '@/lib/api/types';

/** MCC/MNC pairs present in the stored data (for the operator filter); null until loaded or when unavailable. */
export function useCellOperators(enabled: boolean, region?: string): CellOperator[] | null {
  const [operators, setOperators] = useState<CellOperator[] | null>(null);

  useEffect(() => {
    if (!enabled) return;
    const controller = new AbortController();
    api
      .get<{ data: CellOperator[] }>('/cell-locations/operators', { params: region ? { region } : {}, signal: controller.signal })
      .then((r) => setOperators(r.data.data))
      .catch(() => undefined);
    return () => controller.abort();
  }, [enabled, region]);

  return operators;
}
