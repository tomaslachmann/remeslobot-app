import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';

const texts = proposalTexts.appointmentRequest;

const labels = new Map([
  ['confirm', texts.confirm],
  ['propose', texts.propose],
  ['decline', texts.decline],
]);

/**
 * Podržení čeká na řemeslníka (28a): věta, karta a Potvrdit, Jiný čas, Odmítnout.
 * TODO(#614): kdo a kdy; návrh nese jen ID a verzi termínu a API termín číst neumí.
 * TODO(#216): „Jiný čas“ návrh zavře, ale server `propose` zatím neprovede a nic na to nenavazuje.
 */
export const appointmentRequestContent: QuestionContent<'appointment_request'> = () => ({
  sentence: texts.sentence,
  widget: { kind: 'card', content: { header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' }, text: { body: texts.held } } },
  primary: 'confirm',
  labelOf: (option) => labels.get(option),
});
