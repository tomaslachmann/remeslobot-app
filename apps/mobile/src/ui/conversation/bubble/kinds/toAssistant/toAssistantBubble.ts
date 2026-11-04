import { colors } from '../../../../theme';
import type { BubbleKind } from '../../bubbleKind';

/**
 * Tvoje zpráva Báře v rozhovoru (návrh „Odeslaná uživatelem · text / hlasem“): tmavá bublina
 * zprava, 15 polotučně. Čtečka přečte „Ty“.
 */
export const toAssistantBubble: BubbleKind<object> = {
  side: 'end',
  form: 'conversation',
  look: () => ({ background: colors.fill.ink, outline: null, text: colors.text.onInk }),
  speaker: () => 'Ty',
};
