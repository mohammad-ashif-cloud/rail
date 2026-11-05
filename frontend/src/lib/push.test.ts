import { describe, expect, it } from 'vitest';
import { base64UrlToBytes } from './push';

describe('base64UrlToBytes', () => {
  it('decodes unpadded URL-safe base64 (VAPID public keys)', () => {
    expect([...base64UrlToBytes('-_8')]).toEqual([0xfb, 0xff]);
    expect([...base64UrlToBytes('AQID')]).toEqual([1, 2, 3]);
    expect(base64UrlToBytes('BGr7GyfaxXXt0gZ04bVekSXDnHk_HWMu4xb-zOqtUX8qGR3C_Do_A0t64j4czE9ROz6I4IwlBcaWWlOKSSfn1Aw')).toHaveLength(65);
  });
});
