import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';
import { labelsFrom } from '../optionLabels/labelsFrom';

const texts = proposalTexts.weekendReminders;

const labelOf = labelsFrom({ allow: texts.allow, keep: texts.keep });

/**
 * Připomínka neodešla, protože řemeslník má víkend výslovně zakázaný: platí zákaz i pro připomínky?
 * Otázka větou (9a); server neposílá nic, co by patřilo do karty, odpověď se pamatuje.
 */
export const weekendRemindersContent: QuestionContent<'weekend_reminders'> = () => ({ sentence: texts.sentence, labelOf });
