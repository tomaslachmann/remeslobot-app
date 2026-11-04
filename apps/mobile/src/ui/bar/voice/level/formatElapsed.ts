/** Čas nahrávání jako na hodinkách: 6 s → „0:06“, 65 s → „1:05“. */
export function formatElapsed(seconds: number): string {
  const whole = Math.max(0, Math.floor(seconds));

  return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
}
