import { afterEach, describe, expect, it, vi } from 'vitest';
import { watchLocation } from './location';

type Success = (p: GeolocationPosition) => void;
type Failure = (e: GeolocationPositionError) => void;

function fakeGeolocation() {
  const calls: { success: Success; failure: Failure }[] = [];
  const geo = {
    watchPosition: vi.fn((success: Success, failure: Failure) => {
      calls.push({ success, failure });
      return 7;
    }),
    clearWatch: vi.fn(),
  };
  Object.defineProperty(navigator, 'geolocation', { value: geo, configurable: true });
  return { geo, calls };
}

const error = (code: number) => ({ code, PERMISSION_DENIED: 1, POSITION_UNAVAILABLE: 2, TIMEOUT: 3, message: '' }) as GeolocationPositionError;

describe('watchLocation in a browser', () => {
  afterEach(() => {
    Reflect.deleteProperty(navigator, 'geolocation');
  });

  it('maps positions to fixes and stops the watch on cleanup', async () => {
    const { geo, calls } = fakeGeolocation();
    const onFix = vi.fn();
    const stop = await watchLocation(onFix, vi.fn());
    calls[0].success({ coords: { latitude: 20, longitude: 78, accuracy: 15, speed: 12 }, timestamp: 1000 } as GeolocationPosition);
    expect(onFix).toHaveBeenCalledWith({ lat: 20, lng: 78, accuracy: 15, speed: 12, timestamp: 1000 });
    stop();
    expect(geo.clearWatch).toHaveBeenCalledWith(7);
  });

  it('reports a refused permission and a lost signal, and ignores timeouts', async () => {
    const { calls } = fakeGeolocation();
    const onError = vi.fn();
    await watchLocation(vi.fn(), onError);
    calls[0].failure(error(1));
    calls[0].failure(error(2));
    calls[0].failure(error(3));
    expect(onError.mock.calls).toEqual([['denied'], ['no-signal']]);
  });
});
