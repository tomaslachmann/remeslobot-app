import { choicesFrom, writtenChoice, type FailureAction, type ProposalAnswer, type ProposalChoice, type ProposalFace, type ProposalModule, type ProposalOf, type ProposalWidget } from '@/conversation/proposals/proposalModule';
import type { ReaderGender } from '@/session/useReaderGender';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { accessOfferContent } from './contents/accessOffer/accessOfferContent';
import { appointmentRequestContent } from './contents/appointmentRequest/appointmentRequestContent';
import { appointmentTimeContent } from './contents/appointmentTime/appointmentTimeContent';
import { appointmentUnconfirmedContent } from './contents/appointmentUnconfirmed/appointmentUnconfirmedContent';
import { collisionResolutionContent } from './contents/collisionResolution/collisionResolutionContent';
import { contactJobContent } from './contents/contactJob/contactJobContent';
import { customerNoteContent } from './contents/customerNote/customerNoteContent';
import { handoffContent } from './contents/handoff/handoffContent';
import { initiatedLimitContent } from './contents/initiatedLimit/initiatedLimitContent';
import { learningContent } from './contents/learning/learningContent';
import { phoneContactContent } from './contents/phoneContact/phoneContactContent';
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
  /** Věta navíc pod větou otázky. */
  readonly note?: string;
  /** Číslo, k němuž karta dohledá jméno v kontaktech telefonu (`ProposalFace`). */
  readonly contactPhone?: string;
  /** Hotové zápisy tahu a karty, na které otázka odkazuje (`ProposalFace`). */
  readonly done?: readonly string[];
  readonly cards?: readonly string[];
  readonly widget?: ProposalWidget;
  readonly primary?: string;
  /**
   * Co se stane dřív, než odpověď odejde na server (#1635): třeba žádost o oprávnění systému. Vyhozená chyba odpověď
   * zastaví a její text ukáže karta pod volbami; ťuknutí ji zkusí znovu.
   */
  readonly beforeAnswer?: (answer: ProposalAnswer) => Promise<void>;
  /** Tlačítko pod hlášením, které `beforeAnswer` vyhodilo (`FailureAction`). */
  readonly failureAction?: FailureAction;
  /** Popisek možnosti; `undefined` u možnosti, kterou aplikace nezná. */
  readonly labelOf: (option: string) => string | undefined;
  /** Hotové odpovědi vlastními slovy jako bubliny za možnostmi; text bubliny odejde v `free_text_field`. */
  readonly written?: readonly string[];
};

/**
 * Na co otázka ve výpisu odkazuje: termíny (`appointments`), zpráva zákazníka (`customer_message`,
 * chybí, když na ni návrh neodkazuje), zákazník v místnosti (`room_id`, `customer`) a adresa, kam odejde zpráva, o které karta rozhoduje (`recipient`).
 */
type QuestionReferences = Pick<ProposalOf<'question'>, 'appointments' | 'customer_message' | 'room_id' | 'customer' | 'recipient'>;

/**
 * Obsah otázky s daty `Payload`: z nich a z odkazů výpisu složí, jak otázka vypadá; co říká o tom,
 * kdo čte, je v jeho rodě `reader` (#992). Dnes `reader` žádný produkční druh nečte; šev hlídá
 * `ConversationScreen.readerGender.test.tsx` přes vzorek obsahu jen v testech.
 */
type ContentOf<Payload> = (payload: Payload, references: QuestionReferences, reader: ReaderGender, assistant: Assistant) => QuestionFace;

/** Obsah otázky druhu `Kind`. */
export type QuestionContent<Kind extends QuestionKind> = ContentOf<QuestionPayloadOf<Kind>>;

/**
 * Registr obsahů otázky: každý druh obsahu z kontraktu je modul, který složí větu a popisky
 * možností. Server posílá jen odkazy a termíny, větu skládá aplikace. Nový druh z kontraktu bez
 * modulu typovou kontrolou neprojde.
 */
const questionContents: { readonly [Kind in QuestionKind]: QuestionContent<Kind> } = {
  text: textContent,
  handoff: handoffContent,
  appointment_request: appointmentRequestContent,
  appointment_time: appointmentTimeContent,
  appointment_unconfirmed: appointmentUnconfirmedContent,
  collision_resolution: collisionResolutionContent,
  customer_note: customerNoteContent,
  weekend_reminders: weekendRemindersContent,
  initiated_limit: initiatedLimitContent,
  learning: learningContent,
  access_offer: accessOfferContent,
  phone_contact: phoneContactContent,
  contact_job: contactJobContent,
};

const lookup: Readonly<Record<string, ContentOf<never>>> = questionContents;

/** Obsah otázky z modulu jejího druhu; `null`: druh, který tahle verze aplikace nezná. */
function contentFace(payload: QuestionPayload, references: QuestionReferences, reader: ReaderGender, assistant: Assistant): QuestionFace | null {
  if (!Object.hasOwn(lookup, payload.kind)) return null;
  const content = lookup[payload.kind] as ContentOf<QuestionPayload>;

  return content(payload, references, reader, assistant);
}

/**
 * Otázka: možnosti z výpisu podle obsahu. Pole pro odpověď vlastními slovy (`free_text_field`) karta
 * nemá, formulář do bloku nepatří (7j): vlastní slova jdou z lišty rozhovoru ke kartě, kterou řemeslník
 * ťuknutím připojil k odpovědi (`useCardReply`, #1084). Hotové odpovědi obsahu (`written`) jsou bubliny za možnostmi,
 * jen když server odpověď vlastními slovy bere. Bez karty není pod čím stát schválení, je z něj
 * první odpověď.
 */
export const questionProposal: ProposalModule<'question'> = (proposal, reader, assistant): ProposalFace | null => {
  const { payload, answer_options: options, free_text_field: field } = proposal;
  const face = contentFace(payload, proposal, reader, assistant);
  if (face === null) return null;
  const { sentence, note, contactPhone, done = [], cards = [], widget, primary, labelOf, written = [], beforeAnswer, failureAction } = face;
  const found = choicesFrom(
    options,
    ({ option }) => (typeof option === 'string' ? labelOf(option) : undefined),
    ({ option }) => primary !== undefined && option === primary,
  );
  const guarded = (choice: ProposalChoice): ProposalChoice =>
    beforeAnswer === undefined || choice.answer === undefined ? choice : { ...choice, send: async (target, key) => (await beforeAnswer(choice.answer ?? {}), choice.send(target, key)) };
  const allowance = found.approval?.allowance;
  const approval = found.approval && {
    ...guarded(found.approval),
    ...(allowance ? { allowance: { ...allowance, choices: allowance.choices.map(guarded) } } : {}),
  };
  const chosen = found.replies.map(guarded);
  const replies = field === null ? chosen : [...chosen, ...written.map((text) => writtenChoice(field, text))];

  const words = { sentence, ...(note === undefined ? {} : { note }), ...(contactPhone === undefined ? {} : { contactPhone }), ...(done.length > 0 ? { done } : {}), ...(cards.length > 0 ? { cards } : {}), ...(failureAction ? { failureAction } : {}) };

  return widget ? { ...words, widget, ...(approval ? { approval } : {}), replies } : { ...words, replies: approval ? [approval, ...replies] : replies };
};
