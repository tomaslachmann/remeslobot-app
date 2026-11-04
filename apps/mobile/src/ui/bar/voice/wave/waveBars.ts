import { barSizes } from '../../../theme';

/**
 * Tvar vlnky: sloupky nejsou stejně vysoké, ať vlnka vypadá jako hlas (poměry délek kmitů
 * sloupků z návrhu 0.7 / 0.9 / 1.1 / 0.8 / 1.0 s). Volba agenta k #426: návrh vlnku jen
 * animuje dokola, hlasitost z #282 ji tady zvedá.
 */
const shape = [0.7, 0.9, 1.1, 0.8, 1.0].map((each) => each / 1.1);

/**
 * Výška každého sloupku jako podíl plné výšky: v tichu všechny klesnou na `quiet`, hlas je
 * zvedne podle hlasitosti 0–1 (hodnoty mimo rozsah se ořežou).
 */
export function waveBars(level: number): number[] {
  const { count, quiet } = barSizes.wave;
  const loudness = Math.min(1, Math.max(0, level));

  return Array.from({ length: count }, (_, index) => quiet + (1 - quiet) * loudness * shape[index % shape.length]);
}
