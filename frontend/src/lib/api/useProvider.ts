'use client';

import { useEffect, useState } from 'react';
import axios from 'axios';
import { api } from './client';
import { describeError } from './errors';
import type { ProviderPayload } from './types';

export type ProviderState<T> =
  | { state: 'idle' | 'loading'; payload: null; error: null }
  | { state: 'done'; payload: ProviderPayload<T>; error: null }
  | { state: 'error'; payload: null; error: string };

/**
 * GET a provider-backed endpoint (`{ data, meta }`). `path = null` skips the request. A newer request
 * cancels the previous one, and answers for an earlier path/params are never shown.
 */
export function useProvider<T>(path: string | null, params?: Record<string, string | number | boolean | undefined>): ProviderState<T> {
  const key = path ? `${path}?${JSON.stringify(params ?? {})}` : null;
  const [result, setResult] = useState<{ key: string; value: ProviderState<T> } | null>(null);

  useEffect(() => {
    if (!path || !key) return;
    const controller = new AbortController();
    api
      .get<ProviderPayload<T>>(path, { params, signal: controller.signal })
      .then((r) => setResult({ key, value: { state: 'done', payload: r.data, error: null } }))
      .catch((e) => {
        if (!axios.isCancel(e)) setResult({ key, value: { state: 'error', payload: null, error: describeError(e) } });
      });
    return () => controller.abort();
    // eslint-disable-next-line react-hooks/exhaustive-deps -- `key` captures path + params
  }, [key]);

  if (!key) return { state: 'idle', payload: null, error: null };
  return result?.key === key ? result.value : { state: 'loading', payload: null, error: null };
}

/** The payload's data when the provider answered, else null. */
export function providerData<T>(s: ProviderState<T>): T | null {
  return s.state === 'done' && s.payload.meta.status === 'ok' ? s.payload.data : null;
}
