import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.weekendReminders;

const labelOf = labelsFrom({ allow: texts.allow, keep: texts.keep });

/**
 * Připomínka neodešla, protože řemeslník má víkend výslovně zakázaný: platí zákaz i pro připomínky?
 * Otázka větou (9a); server neposílá nic, co by patřilo do karty, odpověď se pamatuje.
 */
export const weekendRemindersContent: QuestionContent<'weekend_reminders'> = (_payload, _references, _reader, assistant) => ({ sentence: texts.sentence(assistant), labelOf });
