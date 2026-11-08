import { colors, personColor, personSoftFill } from '@/ui/theme';
import type { BubbleKind } from '@/ui/conversation/bubble/bubbleKind';

/** Zákazník v místnosti: jméno a stabilní ID z API, které určí jeho barvu. */
export type CustomerAuthor = { readonly name: string; readonly personId: string };

/**
 * Bublina zákazníka v místnosti (návrh „Místnost · zákazník“): světlý podklad v barvě člověka,
 * inkoust, zleva. Popisek nese jeho jméno v jeho barvě, čtečka jméno přečte.
 */
export const customerBubble: BubbleKind<CustomerAuthor, 'room'> = {
  side: 'start',
  form: 'room',
  look: ({ personId }) => ({ background: personSoftFill(personId), outline: null, text: colors.text.ink }),
  signature: ({ name, personId }) => ({ speaker: [name], tint: personColor(personId).foreground, mark: null }),
};
