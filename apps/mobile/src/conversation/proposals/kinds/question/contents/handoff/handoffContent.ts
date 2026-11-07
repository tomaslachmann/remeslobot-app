import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';

/**
 * Předání: parťák tah nedokončil a řemeslník to musí vzít na sebe. Server posílá jen odkazy a kód
 * důvodu, možnosti žádné; odpovídá se vlastními slovy.
 * TODO(#547): „Napíšu sám“ a přechod do místnosti zákazníka (`room_id`).
 * TODO(#616): kartu předání zavře server, pole pro odpověď se nepřidává.
 */
export const handoffContent: QuestionContent<'handoff'> = () => ({ sentence: proposalTexts.handoff.sentence, labelOf: () => undefined });
