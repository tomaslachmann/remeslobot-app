import { oklch } from './oklch';
import type { TonePair } from './pair';

/**
 * Podklad a písmo v jednom odstínu se stejným jasem a sytostí pro všechny odstíny (návrh 8a):
 * podklad L 0.92 / C 0.05, písmo na něm L 0.40 / C 0.08. Berou ho lidé i dlaždice kategorie,
 * takže se liší jen odstínem.
 */
export function huedTone(hue: number): TonePair {
  return { background: oklch(0.92, 0.05, hue), foreground: oklch(0.4, 0.08, hue) };
}
