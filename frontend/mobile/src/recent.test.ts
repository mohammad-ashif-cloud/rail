import { beforeEach, describe, expect, it } from 'vitest';
import { RECENT_LIMIT, addRecent, clearRecent, readRecent } from './recent';

const train = (n: number) => ({ kind: 'train' as const, href: `/trains/9000${n}`, primary: `9000${n} Test Express` });

beforeEach(() => localStorage.clear());

describe('recent searches', () => {
  it('keeps the newest first, once, and survives a reload', () => {
    let list = addRecent([], train(1));
    list = addRecent(list, train(2));
    list = addRecent(list, train(1));
    expect(list.map((r) => r.href)).toEqual(['/trains/90001', '/trains/90002']);
    expect(readRecent()).toEqual(list);
  });

  it('keeps at most the limit', () => {
    let list = readRecent();
    for (let i = 0; i < RECENT_LIMIT + 3; i++) list = addRecent(list, { ...train(i), href: `/trains/9${i}` });
    expect(list).toHaveLength(RECENT_LIMIT);
    expect(list[0].href).toBe(`/trains/9${RECENT_LIMIT + 2}`);
  });

  it('ignores broken or foreign storage, and clears', () => {
    localStorage.setItem('rv-app-recent', '{not json');
    expect(readRecent()).toEqual([]);
    localStorage.setItem('rv-app-recent', JSON.stringify([{ kind: 'train', href: 'https://evil.example/', primary: 'x' }, train(3)]));
    expect(readRecent()).toEqual([train(3)]);
    expect(clearRecent()).toEqual([]);
    expect(readRecent()).toEqual([]);
  });
});
