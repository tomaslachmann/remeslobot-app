import { choicesFrom, type ProposalModule } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

/**
 * Oznámení: tichá varianta se zprávou, nic neschvaluje. Bublina „Dobře.“ ji vezme na vědomí
 * (9a: u věty, která jen informuje, je odpověď „Dobře.“); bez ní by v rozhovoru zůstala navždy.
 */
export const noticeProposal: ProposalModule<'notice'> = ({ payload, answer_options: options }) => ({
  widget: { kind: 'quiet', content: { text: payload.text } },
  replies: choicesFrom(options, ({ acknowledged }) => (acknowledged === true ? proposalTexts.notice.acknowledge : undefined)).replies,
});
