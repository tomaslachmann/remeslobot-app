import type { AppointmentPart } from '../../../blocks/calendar/appointmentParts';
import { choicesFrom, writtenChoice, type CustomerMessage, type ProposalFace, type ProposalModule, type ProposalOf, type ProposalWidget } from '../../proposalModule';
import { appointmentCollisionContent } from './contents/appointmentCollision/appointmentCollisionContent';
import { appointmentRequestContent } from './contents/appointmentRequest/appointmentRequestContent';
import { appointmentUnconfirmedContent } from './contents/appointmentUnconfirmed/appointmentUnconfirmedContent';
import { customerNoteContent } from './contents/customerNote/customerNoteContent';
import { handoffContent } from './contents/handoff/handoffContent';
import { initiatedLimitContent } from './contents/initiatedLimit/initiatedLimitContent';
import { textContent } from './contents/text/textContent';
import { weekendRemindersContent } from './contents/weekendReminders/weekendRemindersContent';

type QuestionPayload = ProposalOf<'question'>['payload'];

type QuestionKind = QuestionPayload['kind'];

/** Obsah otázky druhu `Kind`; některé obsahy mají v kontraktu společný tvar pro dva druhy. */
export type QuestionPayloadOf<Kind extends QuestionKind> = QuestionPayload extends infer Member
  ? Member extends { readonly kind: infer Named }
    ? Kind extends Named
      ? Member
      : never
    : never
  : never;

/** Jak otázka vypadá: věta, případně karta, možnost, která je schválením, a popisky možností. */
export type QuestionFace = {
  readonly sentence: string;
  readonly widget?: ProposalWidget;
  readonly primary?: string;
  /** Popisek možnosti; `undefined` u možnosti, kterou aplikace nezná. */
  readonly labelOf: (option: string) => string | undefined;
  /** Hotové odpovědi vlastními slovy jako bubliny za možnostmi; text bubliny odejde v `free_text_field`. */
  readonly written?: readonly string[];
};

/**
 * Obsah otázky druhu `Kind`: z dat otázky, termínů, na které odkazuje (`appointments` z výpisu),
 * a zprávy zákazníka, na kterou odkazuje (`customer_message`, chybí-li odkaz, je `undefined`).
 */
export type QuestionContent<Kind extends QuestionKind> = (payload: QuestionPayloadOf<Kind>, appointments: readonly AppointmentPart[], message?: CustomerMessage) => QuestionFace;

/**
 * Registr obsahů otázky: každý druh obsahu z kontraktu je modul, který složí větu a popisky
 * možností. Server posílá jen odkazy a termíny, větu skládá aplikace. Nový druh z kontraktu bez
 * modulu typovou kontrolou neprojde.
 */
const questionContents: { readonly [Kind in QuestionKind]: QuestionContent<Kind> } = {
  text: textContent,
  handoff: handoffContent,
  appointment_request: appointmentRequestContent,
  appointment_unconfirmed: appointmentUnconfirmedContent,
  appointment_collision: appointmentCollisionContent,
  appointment_offer_collision: appointmentCollisionContent,
  customer_note: customerNoteContent,
  weekend_reminders: weekendRemindersContent,
  initiated_limit: initiatedLimitContent,
};

type AnyContent = (payload: QuestionPayload, appointments: readonly AppointmentPart[], message?: CustomerMessage) => QuestionFace;

const lookup: Readonly<Record<string, (payload: never, appointments: readonly AppointmentPart[], message?: CustomerMessage) => QuestionFace>> = questionContents;

/** Obsah otázky z modulu jejího druhu; `null`: druh, který tahle verze aplikace nezná. */
function contentFace(payload: QuestionPayload, appointments: readonly AppointmentPart[], message?: CustomerMessage): QuestionFace | null {
  if (!Object.hasOwn(lookup, payload.kind)) return null;
  const content = lookup[payload.kind] as AnyContent;

  return content(payload, appointments, message);
}

/**
 * Otázka: možnosti z výpisu podle obsahu. Pole pro odpověď vlastními slovy (`free_text_field`) karta
 * nemá, formulář do bloku nepatří (7j); hotové odpovědi obsahu (`written`) jsou bubliny za možnostmi,
 * jen když server odpověď vlastními slovy bere. Bez karty není pod čím stát schválení, je z něj
 * první odpověď.
 */
export const questionProposal: ProposalModule<'question'> = ({ payload, appointments, customer_message: message, answer_options: options, free_text_field: field }): ProposalFace | null => {
  const face = contentFace(payload, appointments, message);
  if (face === null) return null;
  const { sentence, widget, primary, labelOf, written = [] } = face;
  const { approval, replies: chosen } = choicesFrom(
    options,
    ({ option }) => (typeof option === 'string' ? labelOf(option) : undefined),
    ({ option }) => primary !== undefined && option === primary,
  );
  const replies = field === null ? chosen : [...chosen, ...written.map((text) => writtenChoice(field, text))];

  return widget ? { sentence, widget, ...(approval ? { approval } : {}), replies } : { sentence, replies: approval ? [approval, ...replies] : replies };
};
