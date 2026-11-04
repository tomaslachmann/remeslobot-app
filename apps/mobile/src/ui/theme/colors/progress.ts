import { baseFill, baseLine } from './base';
import { fillColor } from './roles';

/** Průběh (návrh „Stavy a odznaky“): hotová část je inkoust, zbytek šedý podklad. */
export const progressColors = {
  value: baseFill.ink,
  /** Dráha tenkého průběhu: Linka jako plocha. */
  track: fillColor(baseLine.divider),
  /** Zbytek děleného průběhu. */
  rest: fillColor('#cfcfcf'),
} as const;
