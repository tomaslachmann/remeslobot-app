import { Orb } from '@/ui/identity/orb/Orb';
import { colors, outlineWidths } from '@/ui/theme';
import type { BubbleKind } from '@/ui/conversation/bubble/bubbleKind';

/** Bára v místnosti: její jméno, jak si ho řemeslník zvolil. */
export type AssistantAuthor = { readonly assistantName: string };

/** Malá koule 14 před podpisem Báry (obrazovky 9a, 17a). */
const orbMark = <Orb size="signature" />;

/**
 * Bublina Báry v místnosti, kde píše zákazníkovi jako AI za tebe (návrh „Místnost · Bára jako
 * AI“): bílá s jemnou linkou, vpravo na tvé straně jako tvoje zprávy, protože píše za tebe
 * (obrazovky 17a a 17b; list komponent ji kreslí zleva). Podepíše se vždy jako AI: popisek
 * „Bára · AI za tebe“ s malou koulí, čtečka „Bára, AI za tebe“.
 */
export const assistantBubble: BubbleKind<AssistantAuthor, 'room'> = {
  side: 'end',
  form: 'room',
  look: () => ({ background: colors.fill.paper, outline: { line: colors.line.bubble, width: outlineWidths.idle }, text: colors.text.ink }),
  signature: ({ assistantName }) => ({ speaker: [assistantName, 'AI za tebe'], tint: colors.text.inkSoft, mark: orbMark }),
};
