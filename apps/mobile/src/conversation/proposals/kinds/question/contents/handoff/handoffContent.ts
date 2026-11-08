import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { customerMessageCard } from '@/conversation/proposals/kinds/question/contents/customerMessage/customerMessageCard';

/**
 * Předání: parťák tah nedokončil a řemeslník to musí vzít na sebe. Server posílá odkazy a kód
 * důvodu, možnosti žádné; odpovídá se vlastními slovy. Pod větou karta, kdo a co chtěl (#645), když
 * ji výpis nese (`customer_message`); bez ní jen věta.
 * TODO(#547): „Napíšu sám“ a přechod do místnosti zákazníka (`room_id`), tam i celá zkrácená zpráva.
 * TODO(#616): kartu předání zavře server, pole pro odpověď se nepřidává.
 */
export const handoffContent: QuestionContent<'handoff'> = (_payload, { customer_message: message }) => ({
  sentence: proposalTexts.handoff.sentence,
  ...(message ? { widget: customerMessageCard(message) } : {}),
  labelOf: () => undefined,
});
