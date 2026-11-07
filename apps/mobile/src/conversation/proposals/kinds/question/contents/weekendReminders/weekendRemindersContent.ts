import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';

const texts = proposalTexts.weekendReminders;

const labels = new Map([
  ['allow', texts.allow],
  ['keep', texts.keep],
]);

/**
 * Připomínka neodešla, protože řemeslník má víkend výslovně zakázaný: platí zákaz i pro připomínky?
 * Otázka větou (9a); server neposílá nic, co by patřilo do karty, odpověď se pamatuje.
 */
export const weekendRemindersContent: QuestionContent<'weekend_reminders'> = () => ({ sentence: texts.sentence, labelOf: (option) => labels.get(option) });
