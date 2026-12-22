import { channelRow } from '@/conversation/proposals/customer/channelRow';
import { customerMessageContent } from '@/conversation/proposals/customer/message/customerMessageCard';
import { proposalPerson, type ProposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { editableOf } from '@/conversation/proposals/lines/cardLines';
import { choicesFrom, type ProposalAnswer, type ProposalApproval, type ProposalChoice, type ProposalModule, type ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { channelNamed } from '@/ui/conversation/channel/channelKinds';
import { appointmentFace } from './appointment/appointmentFace';
import type { CommandFace, CommandName } from './commandFace';
import { documentFace } from './document/documentFace';
import { invoiceFace } from './invoice/invoiceFace';

const texts = proposalTexts.approval;

const replyTextOf = (input: ProposalAnswer) => {
  const { reply } = input;
  const text = typeof reply === 'object' && reply !== null && !Array.isArray(reply) ? reply.text : undefined;

  // Odpověď Báry zákazníkovi (`reply`) ani zpráva zahájená Bárou (`assistant`) od řemeslníka neodcházejí; jeho jménem jde jen `tradesman` (#1038).
  return typeof text === 'string' ? { preview: text, toCustomer: input.initiated_by === 'tradesman' } : {};
};

type FaceOf = (input: ProposalAnswer, person: ProposalPerson | null) => CommandFace;

/**
 * Příkazy, které mají v kartě vlastní obsah. Ostatní nesou všechno ve větě návrhu. Hledá se obecným řetězcem:
 * `command.type` je v kontraktu otevřený a novější server může poslat příkaz mimo výčet.
 */
const commandFaces: ReadonlyMap<string, FaceOf> = new Map<CommandName, FaceOf>([
  ['customer_reply', replyTextOf],
  ['resend_message', ({ reason }) => ({ sentence: reason === undefined ? texts.resend : texts.resendAnyway })],
  ['issue_invoice', invoiceFace],
  ['chain', appointmentFace],
  ['send_quote', (input) => documentFace(input, proposalTexts.quote, editableOf(input))],
  ['resend_document', (input) => documentFace(input, proposalTexts.resendDocument)],
]);

/** Schválení, které odejde s podpisem zařízení: stejná odpověď, jen podepsaná. */
const signedApproval = ({ label, answer, send }: ProposalChoice): ProposalApproval => ({
  label,
  ...(answer ? { answer } : {}),
  signed: true,
  send: (target, key) => send({ ...target, answer: (answer, requestKey) => target.answer(answer, requestKey, { signed: true }) }, key),
});

const decisionLabels = new Map<unknown, string>([
  ['approve', texts.approve],
  ['decline', texts.decline],
]);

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
 * Zpráva zákazníkovi ukáže kanál a adresu, kam by teď odešla (`recipient`, #788; při schválení se spočítá znovu); tam, kam nepůjde, server nic nepošle a řádek chybí.
 * Karta s textem, který po schválení zákazníkovi pošle řemeslník svým jménem (`customer_reply` s `initiated_by = tradesman`, i „napiš mu…“), to řekne (`toCustomer`, #1038); odpověď Báry a zpráva zahájená Bárou ne.
 */
export const approvalProposal: ProposalModule<'approval'> = (proposal) => {
  const { payload: { command, text }, answer_options: options, requires_signature: signed, customer_message: message } = proposal;
  const { sentence: ownSentence, preview, card: { spoken, ...card } = {}, unavailable, toCustomer = false } = commandFaces.get(command.type)?.(Array.isArray(command.input) ? {} : command.input, proposalPerson(proposal)) ?? {};
  const sentence = text ?? ownSentence;
  if (sentence === undefined) return null;
  const channel = proposal.recipient === undefined ? undefined : channelNamed(proposal.recipient.channel);
  const { approval, replies } = choicesFrom(
    options,
    ({ decision }) => decisionLabels.get(decision),
    ({ decision }) => decision === 'approve',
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
    replies,
  };
};
