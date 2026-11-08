import { colors } from '@/ui/theme';
import type { BubbleKind } from '@/ui/conversation/bubble/bubbleKind';

/**
 * Tvoje zpráva Báře v rozhovoru (návrh „Odeslaná uživatelem · text / hlasem“): tmavá bublina
 * zprava, 15 polotučně, bez popisku. Čtečka přečte „Ty“.
 */
export const toAssistantBubble: BubbleKind<object, 'conversation'> = {
  side: 'end',
  form: 'conversation',
  look: () => ({ background: colors.fill.ink, outline: null, text: colors.text.onInk }),
  signature: () => ({ speaker: ['Ty'], tint: colors.text.inkSoft, mark: null }),
};
