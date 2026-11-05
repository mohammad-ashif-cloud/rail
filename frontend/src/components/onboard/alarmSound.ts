'use client';

/**
 * Alarm tone with the Web Audio API (no audio file to cache). Browsers only allow sound after a user gesture,
 * so `unlockAlarmSound()` is called from a click before the alarm can ring.
 */
let context: AudioContext | null = null;

export function unlockAlarmSound(): void {
  try {
    context ??= new AudioContext();
    void context.resume();
  } catch {
    context = null;
  }
}

export const alarmSoundUnlocked = () => context?.state === 'running';

/** Three short high beeps. */
export function playAlarm(): void {
  if (!context || context.state !== 'running') return;
  const start = context.currentTime;
  for (const offset of [0, 0.35, 0.7]) {
    const oscillator = context.createOscillator();
    const gain = context.createGain();
    oscillator.type = 'square';
    oscillator.frequency.value = 880;
    gain.gain.setValueAtTime(0.0001, start + offset);
    gain.gain.exponentialRampToValueAtTime(0.35, start + offset + 0.02);
    gain.gain.exponentialRampToValueAtTime(0.0001, start + offset + 0.25);
    oscillator.connect(gain).connect(context.destination);
    oscillator.start(start + offset);
    oscillator.stop(start + offset + 0.3);
  }
}
