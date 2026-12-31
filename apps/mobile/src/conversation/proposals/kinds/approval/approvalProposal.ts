import { isComposed } from '@/conversation/proposals/agreements/agreementCard';
import type { useAgreementCard } from '@/conversation/proposals/agreements/useAgreementCard';
import { channelRow } from '@/conversation/proposals/customer/channelRow';
import { customerMessageContent } from '@/conversation/proposals/customer/message/customerMessageCard';
import { proposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { editableOf } from '@/conversation/proposals/lines/cardLines';
import { choicesFrom, type ProposalAnswer, type ProposalApproval, type ProposalChoice, type ProposalModule, type ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { channelNamed } from '@/ui/conversation/channel/channelKinds';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { appointmentFace } from './appointment/appointmentFace';
import { commandFacesOf } from './commandFace';
import { documentFace } from './document/documentFace';
import { invoiceFace } from './invoice/invoiceFace';
import { movesFace } from './moves/movesFace';
import { sendTimeFace } from './sendTime/sendTimeFace';
import { sendTimeTexts } from './sendTime/sendTimeTexts';

const texts = proposalTexts.approval;

const replyTextOf = (input: ProposalAnswer) => {
  const reply = typeof input.reply === 'object' && input.reply !== null && !Array.isArray(input.reply) ? input.reply : {};
  const { text, released } = reply;

  // Odpověď Báry zákazníkovi (`reply`) ani zpráva zahájená Bárou (`assistant`) od řemeslníka neodcházejí; jeho jménem jde jen `tradesman` (#1038).
  return typeof text === 'string' ? { preview: text, toCustomer: input.initiated_by === 'tradesman', ...(released === true ? { labels: texts.release, sends: sendTimeTexts.release } : {}) } : {};
};

/** Příkazy, které mají v kartě vlastní obsah. Ostatní, i příkaz mimo výčet kontraktu, nesou všechno ve větě návrhu. */
const commandFaces = commandFacesOf([
  ['customer_reply', replyTextOf],
  ['resend_message', ({ reason }) => ({ fallback: reason === undefined ? texts.resend : texts.resendAnyway })],
  ['issue_invoice', (input, _person, assistant) => ({ ...invoiceFace(input, assistant), sends: sendTimeTexts.issue })],
  ['issue_credit_note', () => ({ sends: sendTimeTexts.issue })],
  ['chain', appointmentFace],
  ['move_appointments', (input) => ({ ...movesFace(input), sends: sendTimeTexts.move })],
  ['send_quote', (input) => ({ ...documentFace(input, proposalTexts.quote, editableOf(input)), sends: sendTimeTexts.quote })],
  ['resend_document', (input) => documentFace(input, proposalTexts.resendDocument)],
]);

/** Souhlas, který odejde s podpisem zařízení: stejná odpověď, jen podepsaná. */
const signedApproval = ({ label, answer, outcome, send }: ProposalChoice): ProposalApproval => ({
  label,
  ...(outcome === undefined ? {} : { outcome }),
  ...(answer ? { answer } : {}),
  signed: true,
  send: (target, key) => send({ ...target, answer: (answer, requestKey) => target.answer(answer, requestKey, { signed: true }) }, key),
});

const labelOf = (decision: unknown, { approve, decline }: { readonly approve: string; readonly decline: string }) =>
  new Map<unknown, string>([
    ['approve', approve],
    ['decline', decline],
  ]).get(decision);

/** Je to souhlas? Podpis zařízení chce každý, i „Ptej se dál“. */
const approves = ({ decision }: ProposalAnswer) => decision === 'approve';

/**
 * Odpověď na jediný střet, kterou souhlas nese (`crossings`, #2470).
 */
const crossingOf = ({ crossings }: ProposalAnswer): unknown => (Array.isArray(crossings) && crossings.length === 1 && typeof crossings[0] === 'object' && crossings[0] !== null && 'decision' in crossings[0] ? crossings[0].decision : undefined);

/** Popisky karty dohody, která se kříží s jinou (#2470). Volba, kterou aplikace nezná (novější server), popisek nemá a neukáže se. */
function crossingLabelOf(answer: ProposalAnswer, assistant: Assistant) {
  if (answer.decision === 'decline') return texts.crossing.decline;
  const decision = approves(answer) ? crossingOf(answer) : undefined;

  return decision === 'act' ? texts.crossing.act(assistant) : decision === 'ask' ? texts.crossing.ask : undefined;
}

/**
 * Slova zákazníka nad návrhem (#801), stejná jako na kartě předání. Oko je od návrhu odliší podkladem
 * a uvozovkami; uvozovky čtečka nečte, proto hned na začátku řekne, že tohle napsal zákazník.
 */
function customerWords(proposal: ProposalOf<'approval'>, message: NonNullable<ProposalOf<'approval'>['customer_message']>) {
  const { header, ...words } = customerMessageContent(message, proposalPerson(proposal));

  return { ...words, header: { ...header, spoken: `${texts.customerWrote}, ${header.spoken}` } };
}

/**
 * Schválení (7j): věta, karta s tím, co odejde, pod ní jediné schválení a odpověď. Bez věty a bez
 * příkazu, kterému aplikace rozumí, se karta přeskočí: souhlas s něčím, co nejde přečíst, nesmí být
 * na jedno ťuknutí. Návrh s `requires_signature` se schvaluje podpisem zařízení (#1784): schválení otevře
 * potvrzovací list a odejde podepsané; odmítnutí se nepodepisuje. Když příkaz řekne, proč schválit nejde
 * (`unavailable`, třeba faktura s odhadem sazby, #1507), schválení je vypnuté s tím důvodem; odpovědět jde dál.
 * Když příkaz odpovídá na zprávu zákazníka, nese výpis `customer_message` a karta ji ukáže nad návrhem,
 * ať je vidět, na co Bára odpovídá; bez ní (zpráva na pokyn řemeslníka, smazaná zpráva) karta nic nepostrádá.
 * Karta termínu od řemeslníka (nabídka, přesun, zrušení: řetěz `chain`) ukáže komu, čas a znění zprávy (#1600).
 * Přesun víc termínů (`move_appointments`, #1611) je ukáže jako seznam s vlastní větou; výčet ze serveru by ho nad kartou opakoval.
 * Zpráva zákazníkovi ukáže kanál a adresu, kam by teď odešla (`recipient`, #788; při schválení se spočítá znovu); tam, kam nepůjde, server nic nepošle a řádek chybí.
 * Když po souhlasu odejde zpráva zákazníkovi, říkají tlačítka místo „Schválit“, kdy odejde (#2550, {@link sendTimeFace});
 * pořadí určuje server, první souhlas je hlavní tlačítko.
 * Kartu dohod počítá server pokaždé znovu (`agreements`, #2538): platí její věta, ne uložená. Víc dohod nebo střetů skládá {@link useAgreementCard}.
 * Karta dohody, která se kříží s jinou, má místo „Schválit“ volby „Jednej sama“ a „Ptej se dál“ (#2470).
 * Karta s textem, který po schválení zákazníkovi pošle řemeslník svým jménem (`customer_reply` s `initiated_by = tradesman`, i „napiš mu…“), to řekne (`toCustomer`, #1038); odpověď Báry a zpráva zahájená Bárou ne.
 */
export const approvalProposal: ProposalModule<'approval'> = (proposal, _reader, assistant) => {
  const { payload: { command, text }, answer_options: options, requires_signature: signed, customer_message: message } = proposal;
  const input = Array.isArray(command.input) ? {} : command.input;
  const { sentence: ownSentence, fallback, preview, card: { spoken, ...card } = {}, unavailable, toCustomer = false, labels = isComposed(proposal) ? proposalTexts.agreements : texts, sends = sendTimeTexts.message } = commandFaces.get(command.type)?.(input, proposalPerson(proposal), assistant) ?? {};
  const sentence = ownSentence ?? proposal.agreements?.text ?? text ?? fallback;
  if (sentence === undefined) return null;
  const channel = proposal.recipient === undefined ? undefined : channelNamed(proposal.recipient.channel);
  const crossed = !isComposed(proposal) && options.some((answer) => 'crossings' in answer);
  const { labelOf: timedLabelOf, outcomeOf, ...notes } = sendTimeFace(proposal, sends, proposal.recipient?.channel ?? input.channel, assistant);
  const { approval, replies } = choicesFrom(
    options,
    (answer) => (crossed ? crossingLabelOf(answer, assistant) : 'send_at' in answer ? timedLabelOf(answer) : labelOf(answer.decision, labels)),
    (answer) => approves(answer) && crossingOf(answer) !== 'ask',
    outcomeOf,
  );

  return {
    sentence,
    widget: {
      kind: 'card',
      content: {
        header: { title: texts.title, badge: 'waitingForYou', ...(spoken === undefined ? {} : { spoken: `${texts.title}: ${spoken}` }) },
        ...(message ? { quote: customerWords(proposal, message) } : {}),
        ...(preview === undefined ? {} : { text: { title: message ? texts.myReply : texts.forCustomer, body: preview } }),
        ...card,
        ...(channel === undefined ? {} : { lead: [...(card.lead ?? []), channelRow(channel, proposal.recipient)] }),
      },
    },
    ...(approval ? { approval: { ...(signed ? signedApproval(approval) : approval), ...(unavailable === undefined ? {} : { unavailable }) } } : {}),
    ...(toCustomer ? { toCustomer } : {}),
    ...notes,
    replies: signed ? replies.map((reply) => (reply.answer && approves(reply.answer) ? signedApproval(reply) : reply)) : replies,
  };
};
