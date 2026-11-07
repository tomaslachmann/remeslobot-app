import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';
import { appointmentRows } from '../appointmentRows/appointmentRows';

const texts = proposalTexts.appointmentRequest;

const labels = new Map([
  ['confirm', texts.confirm],
  ['propose', texts.propose],
  ['decline', texts.decline],
]);

/**
 * Podržení čeká na řemeslníka (28a): věta, karta s tím, kdo a kdy, a Potvrdit, Jiný čas, Odmítnout.
 * TODO(#639): odchylky od 28a: věta (zdroj rezervace a rod), adresa, lhůta, titulek, „podrženo“ nad
 * řádkem místo pod ním a šedá dlaždice místo tmavé.
 * TODO(#216): „Jiný čas“ návrh zavře, ale server `propose` zatím neprovede a nic na to nenavazuje.
 */
export const appointmentRequestContent: QuestionContent<'appointment_request'> = ({ appointment_id }, appointments) => ({
  sentence: texts.sentence,
  widget: {
    kind: 'card',
    content: { header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' }, text: { body: texts.held }, rows: appointmentRows(appointments, [{ id: appointment_id }]) },
  },
  primary: 'confirm',
  labelOf: (option) => labels.get(option),
});
