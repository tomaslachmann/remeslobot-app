import { customerMessageCard } from '@/conversation/proposals/customer/message/customerMessageCard';
import { proposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { choicesFrom, type ProposalModule } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

/**
 * Oznámení: tichá varianta se zprávou, nic neschvaluje. Bublina „Dobře.“ ji vezme na vědomí
 * (9a: u věty, která jen informuje, je odpověď „Dobře.“); bez ní by v rozhovoru zůstala navždy. Oznámení, které jen informuje (`informs_only`, ADR 0049 zásada 8), tlačítko nemá.
 * Když oznámení odkazuje na zprávu zákazníka (`customer_message`, #856), věta stojí nad stejnou
 * kartou kdo a co jako u předání; „Otevřít místnost“ přidá pod kartu `ProposalCard`.
 */
export const noticeProposal: ProposalModule<'notice'> = (proposal) => {
  const { payload, answer_options: options, customer_message: message } = proposal;
  // Oznámení, které jen informuje (`informs_only`), nečeká na nic: bez „Dobře.“, aplikace ho vezme na vědomí sama.
  const { replies } = proposal.informs_only ? { replies: [] } : choicesFrom(options, ({ acknowledged }) => (acknowledged === true ? proposalTexts.notice.acknowledge : undefined));

  return message
    ? { sentence: payload.text, widget: customerMessageCard(message, proposalPerson(proposal)), replies }
    : { widget: { kind: 'quiet', content: { text: payload.text } }, replies };
};
