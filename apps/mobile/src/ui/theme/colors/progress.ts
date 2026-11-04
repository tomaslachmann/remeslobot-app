import { baseFill } from './base';
import { fillColor } from './roles';

/** Průběh (návrh „Stavy a odznaky“): hotová část je inkoust, zbytek šedý podklad. */
export const progressColors = {
  value: baseFill.ink,
  /** Dráha tenkého průběhu, odstín Linky. */
  track: fillColor('#ebebeb'),
  /** Zbytek děleného průběhu. */
  rest: fillColor('#cfcfcf'),
} as const;
