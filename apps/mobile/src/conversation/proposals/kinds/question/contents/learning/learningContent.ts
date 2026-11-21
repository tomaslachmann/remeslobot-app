import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.learning;

/**
 * Nabídka z pozorování (#1214): věta Báry, co se příště změní, a otázka, jestli si to má pamatovat; pod ní věta
 * dohody, která vznikne. Možnosti jsou rozsahy s popiskem ze serveru (pro koho to platí) a „Ne“; jako textová
 * otázka (9a), kartu s důkazem přinese fáze 17.
 */
export const learningContent: QuestionContent<'learning'> = ({ change, sentence, scopes }) => ({
  sentence: `${change} ${texts.question}`,
  note: texts.rule(sentence),
  labelOf: labelsFrom({ ...Object.fromEntries(scopes.map((scope) => [scope.scope_type, scope.label])), discard: texts.discard }),
});
