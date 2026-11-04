import { bubbleSizes, radii, typography } from '../../../../theme';
import type { BubbleForm } from '../bubbleForm';

/**
 * Tvoje zpráva Báře v rozhovoru (návrh „Odpovědi a bubliny“): 15 polotučně, zaoblení 20,
 * nejvýš 85 % šířky.
 * Popisek nemá, v rozhovoru je jasné, kdo mluví.
 */
export const conversationForm: BubbleForm<object> = {
  message: { maxWidth: bubbleSizes.maxWidth.conversation },
  frame: { borderRadius: radii.bubble, ...bubbleSizes.conversation },
  text: typography.calloutStrong,
  details: () => [],
  Label: () => null,
};
