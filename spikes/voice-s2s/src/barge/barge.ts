// Detektor skákání do řeči (`?barge=`): `own` = rozhoduje vlastní detekce režimu (server VAD Realtime,
// GPT-Live), `mai` = navíc MAI-Transcribe-2-Streaming na zvuku volajícího: první interim se slovem, zatímco
// Bára mluví, ji zastaví. O obsahu a konci tahu dál rozhoduje model. Varianty v registru.
import { maiDetector } from './mai/mai-detector.ts';

export type BargeDeps = {
  /** Bára právě mluví (fronta zvuku nebo syntéza). */
  playing(): boolean;
  /** Zastavit Báru: clear do Vonage, zrušit odpověď a syntézu. */
  interrupt(at: number, text: string): void;
  log(type: string, data: Record<string, unknown>): void;
};

export type BargeDetector = { audio(frame: Buffer): void; close(): void };

const own = (): BargeDetector => ({ audio() {}, close() {} });

const detectors: Record<string, (deps: BargeDeps) => BargeDetector> = { own, mai: maiDetector };

export function bargeDetector(name: string | null, deps: BargeDeps): BargeDetector {
  const create = detectors[name ?? 'own'];
  if (create === undefined) throw new Error(`Neznámý detektor ${name} (${Object.keys(detectors).join(', ')})`);
  return create(deps);
}
