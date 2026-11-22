import { huedTone } from './huedTone';
import { oklch, toHex } from './oklch';
import { toColorPair, type ColorPair, type TonePair } from './pair';
import { fillColor, lineColor, type FillColor, type LineColor } from './roles';

/**
 * Lidé (návrh 8a): kolem 15 % plochy, šest chladných odstínů se stejným jasem i sytostí.
 * Barvy lidí jsou jen podklady a avatary; text na nich je tmavý odstín téže barvy, nikdy
 * bílý (8b, pravidlo 2). Sedmý člověk opakuje odstín, rozliší ho iniciála.
 */
export const peopleHues = [200, 235, 265, 295, 325, 355] as const;

/** Podklad a písmo člověka (`huedTone`, stejné jako dlaždice kategorie). */
export const peopleTones: readonly TonePair[] = peopleHues.map((hue) => huedTone(hue));

export const peopleColors: readonly ColorPair[] = peopleTones.map(toColorPair);

/**
 * Světlejší podklad člověka L 0.94 / C 0.04 (návrh: bublina zákazníka v místnosti a záhlaví
 * místnosti). Text na něm je inkoust.
 */
export const peopleSoftFills: readonly FillColor[] = peopleHues.map((hue) => fillColor(toHex(oklch(0.94, 0.04, hue))));

/** Obrys návrhu v odstínu člověka L 0.75 / C 0.08 (návrh 7f: návrh v týdnu, měsíci a dni). */
export const peopleLines: readonly LineColor[] = peopleHues.map((hue) => lineColor(toHex(oklch(0.75, 0.08, hue))));

/**
 * Barva člověka podle jeho stabilního ID (UUID z API): stejný člověk má vždy stejnou barvu
 * na každém zařízení a po každém spuštění, bez seznamu jmen a bez ukládání. Odstín vybere
 * otisk FNV-1a z ID.
 */
export function personColor(personId: string): ColorPair {
  return peopleColors[personHueIndex(personId)];
}

/** Světlejší podklad člověka ve stejném odstínu jako `personColor` (bublina zákazníka). */
export function personSoftFill(personId: string): FillColor {
  return peopleSoftFills[personHueIndex(personId)];
}

/** Obrys návrhu člověka ve stejném odstínu jako `personColor`. */
export function personLine(personId: string): LineColor {
  return peopleLines[personHueIndex(personId)];
}

function personHueIndex(personId: string): number {
  return fnv1a(personId) % peopleHues.length;
}

function fnv1a(text: string): number {
  let hash = 0x811c9dc5;
  for (let index = 0; index < text.length; index += 1) {
    hash ^= text.charCodeAt(index);
    hash = Math.imul(hash, 0x01000193) >>> 0;
  }

  return hash;
}
