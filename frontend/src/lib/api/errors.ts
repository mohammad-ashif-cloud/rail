export class ApiError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly code: string = 'request_error',
    public readonly details?: Record<string, string[]>,
  ) {
    super(message);
    this.name = 'ApiError';
  }

  get isNotFound() {
    return this.status === 404;
  }

  get isUnavailable() {
    return this.status === 0 || this.status >= 500;
  }
}

export function describeError(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 0) return 'The RailVerse API is unreachable. Check that the backend is running.';
    if (error.status === 429) return 'Too many requests. Please wait a moment and try again.';
    return error.message;
  }
  return 'Something went wrong while loading data.';
}
