'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { Bookmark, BookmarkCheck } from 'lucide-react';
import { sessionApi } from '@/lib/api/client';
import { ApiError } from '@/lib/api/errors';
import type { SavedTrain } from '@/lib/api/types';

export function SaveTrainButton({ trainNumber }: { trainNumber: string }) {
  const [state, setState] = useState<'loading' | 'anonymous' | 'saved' | 'unsaved' | 'error'>('loading');

  useEffect(() => {
    sessionApi
      .get<{ data: SavedTrain[] }>('/me/saved-trains')
      .then((r) => setState(r.data.data.some((s) => s.train.train_number === trainNumber) ? 'saved' : 'unsaved'))
      .catch((e) => setState(e instanceof ApiError && e.status === 401 ? 'anonymous' : 'error'));
  }, [trainNumber]);

  if (state === 'anonymous') {
    return (
      <Link href={`/my-trains?next=/trains/${trainNumber}`} className="btn btn-rv-ghost btn-sm d-inline-flex gap-2 align-items-center">
        <Bookmark size={15} /> Sign in to save
      </Link>
    );
  }

  const toggle = async () => {
    const previous = state;
    setState(state === 'saved' ? 'unsaved' : 'saved');
    try {
      if (previous === 'saved') await sessionApi.delete(`/me/saved-trains/${trainNumber}`);
      else await sessionApi.post('/me/saved-trains', { train_number: trainNumber });
    } catch {
      setState(previous);
    }
  };

  return (
    <button
      type="button"
      className="btn btn-rv-ghost btn-sm d-inline-flex gap-2 align-items-center"
      onClick={toggle}
      disabled={state === 'loading' || state === 'error'}
      aria-pressed={state === 'saved'}
    >
      {state === 'saved' ? <BookmarkCheck size={15} /> : <Bookmark size={15} />}
      {state === 'saved' ? 'Saved' : 'Save train'}
    </button>
  );
}
