import { choicesFrom, type ProposalAnswer, type ProposalModule } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

const texts = proposalTexts.approval;

/** Co o odloženém příkazu ví aplikace sama: věta, když ji návrh nenese, a co přesně odejde. */
type CommandFace = { readonly sentence?: string; readonly preview?: string };

const replyTextOf = ({ reply }: ProposalAnswer) => {
  const text = typeof reply === 'object' && reply !== null && !Array.isArray(reply) ? reply.text : undefined;

  return typeof text === 'string' ? { preview: text } : {};
};

/** Příkazy, které mají v kartě vlastní obsah. Ostatní nesou všechno ve větě návrhu. */
const commandFaces = new Map<string, (input: ProposalAnswer) => CommandFace>([
  ['customer_reply', replyTextOf],
  ['resend_message', ({ reason }) => ({ sentence: reason === undefined ? texts.resend : texts.resendAnyway })],
]);

const decisionLabels = new Map<unknown, string>([
  ['approve', texts.approve],
  ['decline', texts.decline],
]);

/**
 * Schválení (7j): věta, karta s tím, co odejde, pod ní jediné schválení a odpověď. Bez věty a bez
 * příkazu, kterému aplikace rozumí, se karta přeskočí: souhlas s něčím, co nejde přečíst, nesmí být
 * na jedno ťuknutí. Podpis zařízení mobil ještě neumí a server by souhlas odmítl
 * (`signature_required`), schválení je proto vypnuté. TODO(#276): podpis a potvrzovací list.
 */
export const approvalProposal: ProposalModule<'approval'> = ({ payload: { command, text }, answer_options: options, requires_signature: signed }) => {
  const { sentence: ownSentence, preview } = commandFaces.get(command.type)?.(Array.isArray(command.input) ? {} : command.input) ?? {};
  const sentence = text ?? ownSentence;
  if (sentence === undefined) return null;
  const { approval, replies } = choicesFrom(
    options,
    ({ decision }) => decisionLabels.get(decision),
    ({ decision }) => decision === 'approve',
  );

  return {
    sentence,
    ...(signed ? { note: texts.signatureMissing } : {}),
    widget: {
      kind: 'card',
      content: { header: { title: texts.title, badge: 'waitingForYou' }, ...(preview === undefined ? {} : { text: { title: texts.forCustomer, body: preview } }) },
    },
    ...(approval ? { approval: { ...approval, disabled: signed } } : {}),
    replies,
  };
};
