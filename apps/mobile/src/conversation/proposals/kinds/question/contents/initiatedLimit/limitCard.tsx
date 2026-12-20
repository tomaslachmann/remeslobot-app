import type { ReactElement } from 'react';
import { channelKinds, channelNamed, type ChannelName } from '@/ui/conversation/channel/channelKinds';
import { channelRow } from '@/conversation/proposals/customer/channelRow';
import type { ProposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { recipientRow } from '@/conversation/proposals/customer/recipientRow';
import type { ProposalOf, ProposalWidget } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionPayloadOf } from '@/conversation/proposals/kinds/question/questionProposal';

type Withdrawal = NonNullable<QuestionPayloadOf<'initiated_limit'>['withdrawal']>;
type Recipient = NonNullable<ProposalOf<'question'>['recipient']>;

const { forCustomerWith } = proposalTexts.initiatedLimit;
const { forCustomer } = proposalTexts.approval;

/** Komu a kudy jako v 7j: avatar se jménem a pod ním řádek kanálu s adresou ({@link channelRow}); kanál, který aplikace nezná, se vynechá. */
function recipientRows(person: ProposalPerson, channel: ChannelName | undefined, recipient: Recipient | undefined): readonly ReactElement[] {
  return channel === undefined ? [recipientRow(person)] : [recipientRow(person), channelRow(channel, recipient)];
}

/** Text bez příjemce: popisek, s kanálem, když ho aplikace zná. */
function labelledText(body: string, channel: ChannelName | undefined) {
  if (channel === undefined) return { title: forCustomer, body };
  const { title, spoken } = forCustomerWith(channelKinds[channel].label);

  return { title, spokenTitle: spoken, body };
}

/**
 * Karta k stažené zprávě: komu, kudy (kanál a adresa) a co odejde, text zprávy v šedé bublině (7j). Kanál, který
 * aplikace nezná, se vynechá, adresa bez známého kanálu taky (nevíme, co je). Návrh bez místnosti nemá koho ukázat:
 * zůstane popisek a text, bez textu karta není.
 */
export function limitCard(person: ProposalPerson | null, { text, channel: name }: Withdrawal, recipient?: Recipient): ProposalWidget | undefined {
  const channel = name === undefined ? undefined : channelNamed(name);
  if (person !== null) return { kind: 'card', content: { lead: recipientRows(person, channel, channel === undefined ? undefined : recipient), ...(text ? { quote: { text: { body: text } } } : {}) } };
  if (!text) return undefined;

  return { kind: 'card', content: { text: labelledText(text, channel) } };
}
