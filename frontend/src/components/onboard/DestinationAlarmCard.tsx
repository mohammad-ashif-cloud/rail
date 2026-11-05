'use client';

import { useEffect, useMemo, useRef, useState } from 'react';
import { AlarmClock, BellOff } from 'lucide-react';
import { formatLocalTime } from '@/lib/format';
import { alarmDue, isRinging, type AlarmTrigger, type DestinationAlarm } from '@/lib/onboard/alarm';
import type { JourneyPack } from '@/lib/onboard/pack';
import type { PlacedStop } from '@/lib/onboard/route';
import { savePack } from '@/lib/onboard/store';
import { Banner } from '@/components/ui/Banner';
import { alarmSoundUnlocked, playAlarm, unlockAlarmSound } from './alarmSound';

const KM_OPTIONS = [2, 5, 10, 20];
const MINUTE_OPTIONS = [10, 15, 30];
const RING_EVERY_MS = 3_000;

const time = (ms: number | null) => (ms === null ? '—' : formatLocalTime(new Date(ms).toISOString()));

/**
 * "Wake me before my stop": rings on this device, offline. Works only while the page is open (the screen wake lock
 * from GPS tracking keeps it that way); a background alarm needs the native app (roadmap phase 3).
 */
export function DestinationAlarmCard({
  pack,
  halts,
  gps,
  now,
  trackingOn,
  onUpdate,
}: {
  pack: JourneyPack;
  halts: PlacedStop[];
  gps: { alongKm: number; timestamp: number } | null;
  now: number;
  trackingOn: boolean;
  onUpdate: (pack: JourneyPack) => void;
}) {
  const alarm = pack.alarm ?? null;
  const [soundReady, setSoundReady] = useState(false);
  const destination = useMemo(() => (alarm ? (halts.find((h) => h.sequence === alarm.sequence) ?? null) : null), [alarm, halts]);
  const store = (next: JourneyPack) => {
    onUpdate(next);
    void savePack(next).catch(() => undefined);
  };
  const storeRef = useRef(store);
  useEffect(() => {
    storeRef.current = store;
  });

  // Check the alarm on every GPS fix and clock tick.
  useEffect(() => {
    if (!alarm || alarm.firedAt) return;
    const trigger = alarmDue(alarm, halts, gps, now);
    if (!trigger) return;
    storeRef.current({ ...pack, alarm: { ...alarm, firedAt: new Date().toISOString(), firedBy: trigger } });
    void notify(destination?.name ?? 'your stop', trigger, pack.id);
  }, [alarm, halts, gps, now, pack, destination]);

  // Ring until stopped (or for two minutes); the ring state lives in the saved alarm, so a reload keeps ringing.
  const ringing = isRinging(alarm, now) ? (alarm?.firedBy ?? null) : null;
  const ringingNow = ringing !== null;
  const stopRinging = () => alarm && store({ ...pack, alarm: { ...alarm, acknowledged: true } });
  useEffect(() => {
    if (!ringingNow) return;
    const ring = () => {
      playAlarm();
      navigator.vibrate?.([400, 200, 400, 200, 400]);
    };
    ring();
    const id = setInterval(ring, RING_EVERY_MS);
    return () => {
      clearInterval(id);
      navigator.vibrate?.(0);
    };
  }, [ringingNow]);

  // After a reload the sound is locked again: the next tap anywhere unlocks it.
  useEffect(() => {
    if (!alarm || alarm.firedAt) return;
    const unlock = () => {
      unlockAlarmSound();
      setSoundReady(alarmSoundUnlocked());
    };
    document.addEventListener('pointerdown', unlock, { once: true });
    return () => document.removeEventListener('pointerdown', unlock);
  }, [alarm]);

  const arm = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const data = new FormData(e.currentTarget);
    unlockAlarmSound();
    setSoundReady(alarmSoundUnlocked());
    if ('Notification' in window && Notification.permission === 'default') void Notification.requestPermission();
    const next: DestinationAlarm = {
      sequence: Number(data.get('sequence')),
      km: Number(data.get('km')),
      minutesBefore: Number(data.get('minutes')),
      timetableBackup: data.get('backup') === 'on',
      firedAt: null,
    };
    store({ ...pack, alarm: next });
  };
  const clear = () => store({ ...pack, alarm: null });

  const choices = halts.slice(1);
  const defaultSequence = choices[choices.length - 1]?.sequence;

  return (
    <section className="rv-card" aria-label="Destination alarm">
      <h2 className="h6 d-flex align-items-center gap-2 mb-2">
        <AlarmClock size={16} aria-hidden /> Destination alarm
      </h2>

      {ringing && (
        <div className="rv-alarm-ringing mb-3" role="alert">
          <div className="fw-semibold">
            {ringing.basis === 'gps'
              ? `${destination?.name ?? 'Your stop'} is about ${ringing.remainingKm.toFixed(1)} km away (your phone's GPS).`
              : `${destination?.name ?? 'Your stop'} is due at ${time(ringing.dueAt)} by the timetable (no recent GPS fix; the train may be late).`}
          </div>
          <button type="button" className="btn btn-sm btn-rv mt-2" onClick={stopRinging}>
            <BellOff size={14} aria-hidden /> Stop alarm
          </button>
        </div>
      )}

      {!alarm ? (
        choices.length === 0 ? (
          <p className="small text-muted-rv mb-0">This route has no halts to set an alarm for.</p>
        ) : (
          <form onSubmit={arm} className="row g-2 align-items-end">
            <div className="col-12">
              <label htmlFor="rv-alarm-stop" className="form-label small text-muted-rv mb-1">
                My stop
              </label>
              <select id="rv-alarm-stop" name="sequence" className="form-select form-select-sm" defaultValue={defaultSequence}>
                {choices.map((h) => (
                  <option key={h.sequence} value={h.sequence}>
                    {h.name} ({h.code}) · {time(h.arrival ?? h.departure)}
                  </option>
                ))}
              </select>
            </div>
            <div className="col-6">
              <label htmlFor="rv-alarm-km" className="form-label small text-muted-rv mb-1">
                Ring when GPS is within
              </label>
              <select id="rv-alarm-km" name="km" className="form-select form-select-sm" defaultValue={10}>
                {KM_OPTIONS.map((k) => (
                  <option key={k} value={k}>
                    {k} km
                  </option>
                ))}
              </select>
            </div>
            <div className="col-6">
              <label htmlFor="rv-alarm-min" className="form-label small text-muted-rv mb-1">
                Timetable backup
              </label>
              <select id="rv-alarm-min" name="minutes" className="form-select form-select-sm" defaultValue={15}>
                {MINUTE_OPTIONS.map((m) => (
                  <option key={m} value={m}>
                    {m} min before
                  </option>
                ))}
              </select>
            </div>
            <div className="col-12">
              <div className="form-check small">
                <input className="form-check-input" type="checkbox" id="rv-alarm-backup" name="backup" defaultChecked />
                <label className="form-check-label text-muted-rv" htmlFor="rv-alarm-backup">
                  Use the timetable when there has been no GPS fix for 5 minutes
                </label>
              </div>
            </div>
            <div className="col-12">
              <button type="submit" className="btn btn-sm btn-rv">
                Set alarm
              </button>
            </div>
          </form>
        )
      ) : (
        <>
          <p className="mb-1">
            {alarm.firedAt ? 'Rang for ' : 'Set for '}
            <strong>{destination?.name ?? 'your stop'}</strong>
            {alarm.firedAt
              ? ` at ${formatLocalTime(alarm.firedAt)}.`
              : `: rings ${alarm.km} km before by GPS${alarm.timetableBackup ? `, or ${alarm.minutesBefore} min before the scheduled ${time(destination?.arrival ?? destination?.departure ?? null)} without GPS` : ''}.`}
          </p>
          <button type="button" className="btn btn-sm btn-rv-ghost" onClick={clear}>
            {alarm.firedAt ? 'Clear' : 'Cancel alarm'}
          </button>
          {!alarm.firedAt && (
            <div className="mt-2 d-flex flex-column gap-2">
              {!trackingOn && <Banner tone="warn">GPS tracking is off, so only the timetable backup can ring. Turn on &ldquo;Track with my GPS&rdquo; above.</Banner>}
              {!soundReady && <p className="small text-faint mb-0">Tap anywhere on the page once to allow the alarm sound.</p>}
            </div>
          )}
        </>
      )}
      <p className="small text-faint mt-2 mb-0">Keep this page open with the screen on: browsers stop pages in the background, so the alarm cannot ring then.</p>
    </section>
  );
}

async function notify(stop: string, trigger: AlarmTrigger, packId: string) {
  if (!('Notification' in window) || Notification.permission !== 'granted') return;
  const title = `Approaching ${stop}`;
  const body =
    trigger.basis === 'gps'
      ? `About ${trigger.remainingKm.toFixed(1)} km to go, by your phone's GPS.`
      : `Due at ${time(trigger.dueAt)} by the timetable (no recent GPS fix).`;
  const options: NotificationOptions = { body, tag: 'destination-alarm', icon: '/icons/icon-192.png', requireInteraction: true, data: { url: `/onboard#${encodeURIComponent(packId)}` } };
  try {
    const registration = await Promise.race([navigator.serviceWorker?.ready, new Promise<null>((r) => setTimeout(() => r(null), 2_000))]);
    if (registration) await registration.showNotification(title, options);
    else new Notification(title, options);
  } catch {
    // The in-page alarm still rings.
  }
}
