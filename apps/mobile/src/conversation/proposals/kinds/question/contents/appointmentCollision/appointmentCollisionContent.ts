import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';

const texts = proposalTexts.appointmentCollision;

const labels = new Map([
  ['accept', texts.accept],
  ['decline', texts.decline],
]);

/**
 * Srážka dvou čekajících termínů (obě otázky mají v kontraktu stejný tvar): návrh řešení a tlačítka.
 * Jména z návrhu číst nejde, nese jen ID termínů.
 * TODO(#614): kdo a kdy, až je API pošle. Jiné časy (`alternatives`) se zatím neukazují: server je
 * posílá v UTC, ne v pásmu firmy, a karta by ukázala posunutý čas.
 */
export const appointmentCollisionContent: QuestionContent<'appointment_collision' | 'appointment_offer_collision'> = ({ kind }) => ({
  sentence: texts.sentence[kind],
  widget: { kind: 'card', content: { header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' } } },
  primary: 'accept',
  labelOf: (option) => labels.get(option),
});
