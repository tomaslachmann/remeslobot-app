import type { AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import type { ProposalWidget } from '@/conversation/proposals/proposalModule';
import { appointmentRows } from './appointmentRows';

/** Texty karty podrženého termínu: titulek a věta o tom, co s termínem v kalendáři je. */
type HeldTexts = { readonly title: string; readonly held: string };

/**
 * Karta jednoho termínu, který v kalendáři drží místo a čeká na rozhodnutí: hlavička, věta
 * o podržení a řádek s tím, kdo a kdy. Termín, který ve výpisu chybí, řádek nemá.
 */
export const heldAppointmentCard = ({ title, held }: HeldTexts, appointments: readonly AppointmentPart[], id: string): ProposalWidget => ({
  kind: 'card',
  content: { header: { icon: 'calendar', title, badge: 'waitingForYou' }, text: { body: held }, rows: appointmentRows(appointments, [{ id }]) },
});
