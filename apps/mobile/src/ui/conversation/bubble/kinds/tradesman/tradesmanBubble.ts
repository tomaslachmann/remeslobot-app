import { colors } from '../../../../theme';
import type { BubbleKind } from '../../bubbleKind';

/**
 * Tvoje bublina v místnosti, kde píšeš zákazníkovi sám (návrh „Místnost · ty“): inkoust
 * zprava. Čtečka přečte „Ty osobně“ podle popisku v místnosti z návrhu.
 */
export const tradesmanBubble: BubbleKind<object> = {
  side: 'end',
  form: 'room',
  look: () => ({ background: colors.fill.ink, outline: null, text: colors.text.onInk }),
  speaker: () => 'Ty osobně',
};
