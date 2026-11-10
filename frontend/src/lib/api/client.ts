'use client';

import axios, { AxiosError } from 'axios';
import { publicApiBase } from '@/lib/config';
import { ApiError } from './errors';

/** Browser client for public, unauthenticated API calls (same-origin proxy on the website, see config.ts). */
export const api = axios.create({
  baseURL: publicApiBase,
  timeout: 15000,
  headers: { Accept: 'application/json' },
});

/** Browser client for the Next.js session proxy (authenticated user features). */
export const sessionApi = axios.create({
  baseURL: '/api/session',
  timeout: 15000,
  headers: { Accept: 'application/json' },
});

function toApiError(error: AxiosError<{ error?: { message?: string; code?: string; details?: Record<string, string[]> } }>) {
  if (!error.response) return new ApiError('The RailVerse API is unreachable.', 0, 'unreachable');
  const body = error.response.data?.error;
  return new ApiError(body?.message ?? `Request failed (${error.response.status})`, error.response.status, body?.code, body?.details);
}

for (const instance of [api, sessionApi]) {
  instance.interceptors.response.use(
    (response) => response,
    (error: AxiosError) => {
      if (axios.isCancel(error)) return Promise.reject(error);
      return Promise.reject(toApiError(error as AxiosError<never>));
    },
  );
}
