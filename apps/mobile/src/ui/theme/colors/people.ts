import { oklch } from './oklch';
import { toColorPair, type ColorPair, type TonePair } from './pair';

/**
 * Lidé (návrh 8a): kolem 15 % plochy, šest chladných odstínů se stejným jasem i sytostí.
 * Barvy lidí jsou jen podklady a avatary; text na nich je tmavý odstín téže barvy, nikdy
 * bílý (8b, pravidlo 2). Sedmý člověk opakuje odstín, rozliší ho iniciála.
 */
export const peopleHues = [200, 235, 265, 295, 325, 355] as const;

/** Podklad L 0.92 / C 0.05, písmo na něm L 0.40 / C 0.08. */
export const peopleTones: readonly TonePair[] = peopleHues.map((hue) => ({
  background: oklch(0.92, 0.05, hue),
  foreground: oklch(0.4, 0.08, hue),
}));

export const peopleColors: readonly ColorPair[] = peopleTones.map(toColorPair);

/**
 * Barva člověka podle jeho stabilního ID (UUID z API): stejný člověk má vždy stejnou barvu
 * na každém zařízení a po každém spuštění, bez seznamu jmen a bez ukládání. Odstín vybere
 * otisk FNV-1a z ID.
 */
export function personColor(personId: string): ColorPair {
  return peopleColors[fnv1a(personId) % peopleColors.length];
}

function fnv1a(text: string): number {
  let hash = 0x811c9dc5;
  for (let index = 0; index < text.length; index += 1) {
    hash ^= text.charCodeAt(index);
    hash = Math.imul(hash, 0x01000193) >>> 0;
  }

  return hash;
}
