import { choicesFrom, type ProposalModule } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

/**
 * Oznámení: tichá varianta se zprávou, nic neschvaluje. Bublina „Dobře.“ ji vezme na vědomí
 * (9a: u věty, která jen informuje, je odpověď „Dobře.“); bez ní by v rozhovoru zůstala navždy.
 * Kontakt, který zákazník uvedl sám (#804), je hned pod větou, hotový text i s označením z API.
 */
export const noticeProposal: ProposalModule<'notice'> = ({ payload, answer_options: options, customer }) => ({
  widget: { kind: 'quiet', content: { text: customer?.unverified_contact === undefined ? payload.text : `${payload.text}\n${customer.unverified_contact}` } },
  replies: choicesFrom(options, ({ acknowledged }) => (acknowledged === true ? proposalTexts.notice.acknowledge : undefined)).replies,
});
