import { colors, personSoftFill } from '../../../../theme';
import type { BubbleKind } from '../../bubbleKind';

/** Zákazník v místnosti: jméno pro čtečku a stabilní ID z API, které určí jeho barvu. */
export type CustomerAuthor = { readonly name: string; readonly personId: string };

/**
 * Bublina zákazníka v místnosti (návrh „Místnost · zákazník“): světlý podklad v barvě člověka,
 * inkoust, zleva. Čtečka přečte jeho jméno.
 */
export const customerBubble: BubbleKind<CustomerAuthor> = {
  side: 'start',
  form: 'room',
  look: ({ personId }) => ({ background: personSoftFill(personId), outline: null, text: colors.text.ink }),
  speaker: ({ name }) => name,
};
