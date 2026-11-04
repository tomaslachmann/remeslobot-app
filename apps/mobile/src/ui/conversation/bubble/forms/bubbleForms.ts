import type { TextStyle, ViewStyle } from 'react-native';
import { bubbleSizes, radii, typography } from '../../../theme';

/** Velikost bubliny: zaoblení a odsazení rámu a písmo textu. */
export type BubbleForm = { readonly frame: ViewStyle; readonly text: TextStyle };

/**
 * Registr velikostí bubliny (návrh „Odpovědi a bubliny“): tvoje zpráva Báře je 15 polotučně
 * se zaoblením 20, bubliny v místnosti 14 se zaoblením 18.
 */
export const bubbleForms = {
  conversation: { frame: { borderRadius: radii.bubble, ...bubbleSizes.conversation }, text: typography.calloutStrong },
  room: { frame: { borderRadius: radii.roomBubble, ...bubbleSizes.room }, text: typography.message },
} as const satisfies Record<string, BubbleForm>;

export type BubbleFormName = keyof typeof bubbleForms;
