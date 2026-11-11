import { beforeEach, describe, expect, it } from 'vitest';
import { RECENT_LIMIT, addRecentStation, addRecentTrain, clearRecentTrains, readRecentStations, readRecentTrains } from './recent';

const train = (n: number) => ({ number: `9000${n}`, name: `Test Express ${n}`, from: 'TAAA', to: 'TBBB' });
const station = (code: string) => ({ code, name: `Test Station ${code}`, state: null });

beforeEach(() => localStorage.clear());

describe('recent trains', () => {
  it('keeps the newest first, once, and survives a reload', () => {
    let list = addRecentTrain([], train(1));
    list = addRecentTrain(list, train(2));
    list = addRecentTrain(list, train(1));
    expect(list.map((t) => t.number)).toEqual(['90001', '90002']);
    expect(readRecentTrains()).toEqual(list);
  });

  it('keeps the last five', () => {
    let list = readRecentTrains();
    for (let i = 0; i < 8; i++) list = addRecentTrain(list, train(i));
    expect(RECENT_LIMIT).toBe(5);
    expect(list.map((t) => t.number)).toEqual(['90007', '90006', '90005', '90004', '90003']);
  });

  it('ignores broken or foreign storage, and clears', () => {
    localStorage.setItem('rv-app-recent-trains', '{not json');
    expect(readRecentTrains()).toEqual([]);
    localStorage.setItem('rv-app-recent-trains', JSON.stringify([{ number: '<script>', name: 'x', from: null, to: null }, train(3)]));
    expect(readRecentTrains()).toEqual([train(3)]);
    expect(clearRecentTrains()).toEqual([]);
    expect(readRecentTrains()).toEqual([]);
  });
});

describe('recent stations', () => {
  it('keeps the last five stations picked, newest first', () => {
    let list = readRecentStations();
    for (const code of ['TAAA', 'TBBB', 'TCCC', 'TDDD', 'TEEE', 'TFFF', 'TBBB']) list = addRecentStation(list, station(code));
    expect(list.map((s) => s.code)).toEqual(['TBBB', 'TFFF', 'TEEE', 'TDDD', 'TCCC']);
    expect(readRecentStations()).toEqual(list);
  });
});
