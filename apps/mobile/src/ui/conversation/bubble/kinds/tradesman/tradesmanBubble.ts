import { colors } from '@/ui/theme';
import type { BubbleKind } from '@/ui/conversation/bubble/bubbleKind';

/**
 * Tvoje bublina v místnosti, kde píšeš zákazníkovi sám (návrh „Místnost · ty“): inkoust
 * zprava, nad ní popisek „Ty osobně“, který přečte i čtečka.
 *
 * TODO(#596): „Ty osobně“ platí, jen dokud píše jeden člověk; zprávu jiného člověka z firmy to označí špatně.
 */
export const tradesmanBubble: BubbleKind<object, 'room'> = {
  side: 'end',
  form: 'room',
  look: () => ({ background: colors.fill.ink, outline: null, text: colors.text.onInk }),
  signature: () => ({ speaker: ['Ty osobně'], tint: colors.text.inkSoft, mark: null }),
};
