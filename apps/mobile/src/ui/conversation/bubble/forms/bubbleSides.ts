import type { ViewStyle } from 'react-native';
import { radii } from '../../../theme';

/** Strana bubliny: zarovnání a roh s ocáskem u mluvčího. */
export type BubbleSide = { readonly align: 'flex-start' | 'flex-end'; readonly tail: ViewStyle };

/**
 * Registr stran (návrh „Odpovědi a bubliny“): druhý člověk a Bára v místnosti mluví zleva
 * s ocáskem vlevo dole, ty zprava s ocáskem vpravo dole.
 */
export const bubbleSides = {
  start: { align: 'flex-start', tail: { borderBottomLeftRadius: radii.bubbleTail } },
  end: { align: 'flex-end', tail: { borderBottomRightRadius: radii.bubbleTail } },
} as const satisfies Record<string, BubbleSide>;

export type BubbleSideName = keyof typeof bubbleSides;
