import { bubbleSizes, radii, typography } from '@/ui/theme';
import type { BubbleForm } from '@/ui/conversation/bubble/forms/bubbleForm';

/**
 * Tvoje zpráva Báře v rozhovoru (návrh „Odpovědi a bubliny“): 15 polotučně, zaoblení 20,
 * nejvýš 85 % šířky.
 * Popisek nemá, v rozhovoru je jasné, kdo mluví.
 */
export const conversationForm: BubbleForm<object> = {
  message: { maxWidth: bubbleSizes.maxWidth.conversation },
  frame: { borderRadius: radii.panel, ...bubbleSizes.conversation },
  text: typography.calloutStrong,
  details: () => [],
  Label: () => null,
};
