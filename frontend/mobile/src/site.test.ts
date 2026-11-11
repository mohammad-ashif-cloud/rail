import { describe, expect, it } from 'vitest';
import { onboardHandoff, siteLink } from './site';

const SITE = 'https://test.example';

describe('siteLink', () => {
  it('joins the site and the path', () => {
    expect(siteLink(`${SITE}/`, '/trains')).toBe(`${SITE}/trains`);
    expect(siteLink(SITE, '/')).toBe(`${SITE}/`);
  });
});

describe('onboardHandoff', () => {
  it('takes over the On-board page with a journey and the GPS request', () => {
    expect(onboardHandoff(`${SITE}/onboard?start=gps#90001%3A2026-11-02`, SITE)).toEqual({
      packId: '90001:2026-11-02',
      trainNumber: '90001',
      journeyDate: '2026-11-02',
      startGps: true,
    });
  });

  it('takes over the plain On-board page', () => {
    expect(onboardHandoff(`${SITE}/onboard`, SITE)).toEqual({ packId: null, trainNumber: null, journeyDate: null, startGps: false });
  });

  it('ignores a malformed journey id', () => {
    expect(onboardHandoff(`${SITE}/onboard#not-a-journey`, SITE)?.packId).toBeNull();
    expect(onboardHandoff(`${SITE}/onboard#%E0%A4`, SITE)?.packId).toBeNull();
  });

  it('leaves other pages and other hosts alone', () => {
    expect(onboardHandoff(`${SITE}/trains/90001`, SITE)).toBeNull();
    expect(onboardHandoff(`${SITE}/onboarding`, SITE)).toBeNull();
    expect(onboardHandoff('https://other.example/onboard', SITE)).toBeNull();
    expect(onboardHandoff(undefined, SITE)).toBeNull();
    expect(onboardHandoff('not a url', SITE)).toBeNull();
  });
});
