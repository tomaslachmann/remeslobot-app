import { colors, outlineWidths } from '../../../../theme';
import type { BubbleKind } from '../../bubbleKind';

/** Bára v místnosti: její jméno, jak si ho řemeslník zvolil. */
export type AssistantAuthor = { readonly assistantName: string };

/**
 * Bublina Báry v místnosti, kde píše zákazníkovi jako AI za tebe (návrh „Místnost · Bára jako
 * AI“): bílá s jemnou linkou, zleva. Čtečka přečte „Bára, AI za tebe“ podle popisku v místnosti
 * z návrhu („Bára · AI za tebe“).
 */
export const assistantBubble: BubbleKind<AssistantAuthor> = {
  side: 'start',
  form: 'room',
  look: () => ({ background: colors.fill.paper, outline: { line: colors.line.bubble, width: outlineWidths.idle }, text: colors.text.ink }),
  speaker: ({ assistantName }) => `${assistantName}, AI za tebe`,
};
