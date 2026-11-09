import type { ReactElement } from 'react';
import { channelKinds, channelNamed, type ChannelName } from '@/ui/conversation/channel/channelKinds';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { Icon } from '@/ui/icon/Icon';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { colors, widgetSizes } from '@/ui/theme';
import type { ProposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import type { ProposalWidget } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionPayloadOf } from '@/conversation/proposals/kinds/question/questionProposal';

type Withdrawal = NonNullable<QuestionPayloadOf<'initiated_limit'>['withdrawal']>;

const { forCustomerWith, recipient } = proposalTexts.initiatedLimit;
const { forCustomer } = proposalTexts.approval;

/** Bez 4. pádu od modelu věta tvar nepotřebuje: jméno stojí samo za popiskem. */
const recipientLabel = ({ accusative, shown }: ProposalPerson) => (accusative === null ? forCustomerWith(shown) : { title: recipient(accusative) });

/** Komu a kudy jako v 7j: avatar se jménem, pod ním řádek kanálu. Kanál bez ikony v registru má jen slovo. */
function recipientRows(person: ProposalPerson, channel: ChannelName | undefined): readonly ReactElement[] {
  const whom = <ListRow key="recipient" leading={<Avatar kind="person" personId={person.personId} initials={person.initial} name={person.shown} size="small" />} {...recipientLabel(person)} />;
  if (channel === undefined) return [whom];
  const { label, icon } = channelKinds[channel];

  return [whom, <ListRow key="channel" leading={icon ? <Icon name={icon} size={widgetSizes.headerIconSize} tint={colors.text.ink} /> : undefined} title={label} />];
}

/** Text bez příjemce: popisek, s kanálem, když ho aplikace zná. */
function labelledText(body: string, channel: ChannelName | undefined) {
  if (channel === undefined) return { title: forCustomer, body };
  const { title, spoken } = forCustomerWith(channelKinds[channel].label);

  return { title, spokenTitle: spoken, body };
}

/**
 * Karta k stažené zprávě: komu, kudy a co odejde (7j). Kanál, který aplikace nezná, se vynechá.
 * Návrh bez místnosti nemá koho ukázat: zůstane popisek a text, bez textu karta není.
 * TODO(#788): adresa pod kanálem a text zprávy v bublině jako v 7j; výpis nese identifikátor člověka, ne adresu v tom kanálu.
 */
export function limitCard(person: ProposalPerson | null, { text, channel: name }: Withdrawal): ProposalWidget | undefined {
  const channel = name === undefined ? undefined : channelNamed(name);
  if (person !== null) return { kind: 'card', content: { lead: recipientRows(person, channel), ...(text ? { text: { body: text } } : {}) } };
  if (!text) return undefined;

  return { kind: 'card', content: { text: labelledText(text, channel) } };
}
