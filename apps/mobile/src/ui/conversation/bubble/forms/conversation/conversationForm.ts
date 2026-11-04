import { bubbleSizes, radii, typography } from '../../../../theme';
import type { BubbleForm } from '../bubbleForm';

/**
 * Tvoje zpráva Báře v rozhovoru (návrh „Odpovědi a bubliny“): 15 polotučně, zaoblení 20.
 * Popisek nemá, v rozhovoru je jasné, kdo mluví.
 */
export const conversationForm: BubbleForm<object> = {
  frame: { borderRadius: radii.bubble, ...bubbleSizes.conversation },
  text: typography.calloutStrong,
  details: () => [],
  Label: () => null,
};
