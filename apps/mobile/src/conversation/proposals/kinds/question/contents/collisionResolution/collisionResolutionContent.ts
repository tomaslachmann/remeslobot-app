import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.collisionResolution;

/**
 * Návrh řešení srážky dvou zákazníků od Báry (#352): věta je ze serveru, `text` říká, co se po souhlasu provede (složil ho
 * kód z kroků), `reason` proč (od Báry). „Souhlasím“ řešení provede, „Nesouhlasím“ nic. Co změnit, řemeslník napíše
 * vlastními slovy.
 *
 * TODO(#112): karta s oběma termíny a jiným časem pod větou patří do fáze 17; teď je to jen věta a volby.
 */
export const collisionResolutionContent: QuestionContent<'collision_resolution'> = ({ text, reason }) => ({
  sentence: `${text} ${reason}`,
  primary: 'accept',
  labelOf: labelsFrom({ accept: texts.accept, decline: texts.decline }),
});
