import { barSizes } from '../../../theme';

/**
 * Tvar vlnky v klidu (s „Omezit pohyb“): sloupky nejsou stejně vysoké, ať vlnka vypadá jako
 * hlas (poměry period kmitů sloupků z návrhu 0.7 / 0.9 / 1.1 / 0.8 / 1.0 s).
 */
const shape = [0.7, 0.9, 1.1, 0.8, 1.0].map((each) => each / 1.1);

/** Hlasitost 0–1; hodnoty mimo rozsah se ořežou. */
const loudness = (level: number) => Math.min(1, Math.max(0, level));

/**
 * Nejvyšší výška sloupku jako podíl plné výšky: v tichu `quiet`, hlas ho zvedne až na plnou
 * výšku. Mezi `quiet` a touhle výškou sloupek kmitá (`brWave`).
 */
export function wavePeak(level: number): number {
  const { quiet } = barSizes.wave;

  return quiet + (1 - quiet) * loudness(level);
}

/** Stojící výška sloupku `index` s „Omezit pohyb“: v tichu `quiet`, hlas ji zvedne podle tvaru. */
export function waveRest(index: number, level: number): number {
  const { quiet } = barSizes.wave;

  return quiet + (1 - quiet) * loudness(level) * shape[index % shape.length];
}
