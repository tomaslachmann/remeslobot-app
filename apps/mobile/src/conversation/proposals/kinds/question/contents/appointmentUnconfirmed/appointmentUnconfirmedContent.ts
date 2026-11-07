import { proposalTexts } from '../../../../proposalTexts';
import type { QuestionContent } from '../../questionProposal';
import { appointmentRows } from '../appointmentRows/appointmentRows';

const texts = proposalTexts.appointmentUnconfirmed;

const labels = new Map([
  ['release', texts.release],
  ['wait', texts.wait],
]);

/**
 * Zákazník termín do lhůty nepotvrdil: věta, karta s tím, kdo a kdy, a Uvolnit nebo Ještě počkat.
 * Jméno je jen v kartě, ve větě by aplikace neznala rod („Kučerová nepotvrdila“). „Ještě počkat“
 * lhůtu jednou prodlouží a pak se termín uvolní sám, proto to karta říká dopředu.
 */
export const appointmentUnconfirmedContent: QuestionContent<'appointment_unconfirmed'> = ({ appointment_id }, appointments) => ({
  sentence: texts.sentence,
  widget: {
    kind: 'card',
    content: { header: { icon: 'calendar', title: texts.title, badge: 'waitingForYou' }, text: { body: texts.held }, rows: appointmentRows(appointments, [{ id: appointment_id }]) },
  },
  primary: 'release',
  labelOf: (option) => labels.get(option),
});
