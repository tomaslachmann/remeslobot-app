import { choicesFrom, type ProposalFace, type ProposalModule, type ProposalOf, type ProposalWidget } from '../../proposalModule';
import { appointmentCollisionContent } from './contents/appointmentCollision/appointmentCollisionContent';
import { appointmentRequestContent } from './contents/appointmentRequest/appointmentRequestContent';
import { handoffContent } from './contents/handoff/handoffContent';
import { textContent } from './contents/text/textContent';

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
};

export type QuestionContent<Kind extends QuestionKind> = (payload: QuestionPayloadOf<Kind>) => QuestionFace;

/**
 * TODO(#171): moduly pro `appointment_unconfirmed`, `customer_note`, `weekend_reminders`
 * a `initiated_limit`; do té doby se takové otázky přeskakují. Nový druh z kontraktu bez modulu
 * typovou kontrolou neprojde.
 */
type ImplementedKind = Exclude<QuestionKind, 'appointment_unconfirmed' | 'customer_note' | 'weekend_reminders' | 'initiated_limit'>;

/**
 * Registr obsahů otázky: každý druh obsahu z kontraktu je modul, který složí větu a popisky
 * možností. Server posílá jen odkazy, větu skládá aplikace.
 */
const questionContents: { readonly [Kind in ImplementedKind]: QuestionContent<Kind> } = {
  text: textContent,
  handoff: handoffContent,
  appointment_request: appointmentRequestContent,
  appointment_collision: appointmentCollisionContent,
  appointment_offer_collision: appointmentCollisionContent,
};

const lookup: Readonly<Record<string, (payload: never) => QuestionFace>> = questionContents;

/** Obsah otázky z modulu jejího druhu; `null`: druh, který tahle verze aplikace nezná. */
function contentFace(payload: QuestionPayload): QuestionFace | null {
  if (!Object.hasOwn(lookup, payload.kind)) return null;
  const content = lookup[payload.kind] as (payload: QuestionPayload) => QuestionFace;

  return content(payload);
}

/**
 * Otázka: možnosti z výpisu podle obsahu. Odpověď vlastními slovy (`free_text_field`) karta nemá,
 * formulář do bloku nepatří (7j). Bez karty není pod čím stát schválení, je z něj první odpověď.
 */
export const questionProposal: ProposalModule<'question'> = ({ payload, answer_options: options }): ProposalFace | null => {
  const face = contentFace(payload);
  if (face === null) return null;
  const { sentence, widget, primary, labelOf } = face;
  const { approval, replies } = choicesFrom(
    options,
    ({ option }) => (typeof option === 'string' ? labelOf(option) : undefined),
    ({ option }) => primary !== undefined && option === primary,
  );

  return widget ? { sentence, widget, ...(approval ? { approval } : {}), replies } : { sentence, replies: approval ? [approval, ...replies] : replies };
};
