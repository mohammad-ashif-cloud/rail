'use client';

import { StateMessage } from '@/components/ui/StateMessage';

export default function ErrorPage({ reset }: { error: Error & { digest?: string }; reset: () => void }) {
  return (
    <div className="container-xxl py-5">
      <StateMessage
        tone="error"
        title="Something went wrong"
        description="We couldn't load this page. The RailVerse API may be temporarily unavailable."
        action={
          <button type="button" className="btn btn-rv" onClick={reset}>
            Try again
          </button>
        }
      />
    </div>
  );
}
