import { colors } from '../../../../theme';
import type { BubbleKind } from '../../bubbleKind';

/**
 * Tvoje bublina v místnosti, kde píšeš zákazníkovi sám (návrh „Místnost · ty“): inkoust
 * zprava, nad ní popisek „Ty osobně“, který přečte i čtečka.
 */
export const tradesmanBubble: BubbleKind<object, 'room'> = {
  side: 'end',
  form: 'room',
  look: () => ({ background: colors.fill.ink, outline: null, text: colors.text.onInk }),
  signature: () => ({ speaker: ['Ty osobně'], tint: colors.text.inkSoft, mark: null }),
};
