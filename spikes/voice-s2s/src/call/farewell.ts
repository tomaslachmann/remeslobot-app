// Kdy po žádosti o zavěšení (end_call, předání hovoru) opravdu zavěsit: až Bára domluví. Rozloučení buď teprve
// přijde, nebo už zní; věta, která čeká na soudce nebo na syntézu, ještě zazní, takže ticho před ní konec není (#1044).
/** Rozloučení řeknutá před žádostí: zavěsit, až je ticho aspoň tak dlouho. */
export const FAREWELL_GAP_MS = 1_500;
/** Nejdéle čekáme na rozloučení po žádosti. */
export const HANGUP_TIMEOUT_MS = 10_000;

export type FarewellState = {
  now: number;
  requestedAt: number;
  /** Kdy naposledy začal úsek řeči Báry. */
  lastSpeechStart: number;
  /** Kdy naposledy Bára zněla nebo měla rozpracovanou řeč. */
  lastBusyAt: number;
  /** Bára zní nebo má rozpracovanou řeč (kontrola věty, syntéza). */
  busy: boolean;
};

/** `spoke` = zavěsit po rozloučení, `timeout` = zavěsit, i když rozloučení nedoznělo, `null` = ještě čekat. */
export function farewellDone({ now, requestedAt, lastSpeechStart, lastBusyAt, busy }: FarewellState): 'spoke' | 'timeout' | null {
  if (now - requestedAt > HANGUP_TIMEOUT_MS) return 'timeout';
  if (busy) return null;
  const spokeAfterRequest = lastSpeechStart > requestedAt;
  return spokeAfterRequest || now - lastBusyAt > FAREWELL_GAP_MS ? 'spoke' : null;
}
