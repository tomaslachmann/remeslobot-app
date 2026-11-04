import { baseFill, baseText } from './base';
import { huedTone } from './huedTone';
import { toColorPair, type ColorPair } from './pair';

/**
 * Odstíny dlaždic kategorie (návrh „Řádek seznamu a dlaždice“): stejný jas a sytost jako lidé
 * (`huedTone`), odstín podle kategorie. Systém je neutrální Plocha s inkoustem.
 */
export const categoryHues = { job: 200, document: 60, money: 155, appointment: 250, people: 295, reminder: 25 } as const;

type HuedCategory = keyof typeof categoryHues;

const hued = Object.fromEntries(Object.entries(categoryHues).map(([category, hue]) => [category, toColorPair(huedTone(hue))])) as Record<HuedCategory, ColorPair>;

/** Barvy dlaždic kategorie; komponenta je bere přes registr kategorií, ne podle názvu. */
export const categoryColors = {
  ...hued,
  system: { background: baseFill.surface, foreground: baseText.ink },
} as const satisfies Record<string, ColorPair>;
