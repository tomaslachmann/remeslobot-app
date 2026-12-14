import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import type { ProposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';

const { forCustomerWith, recipient } = proposalTexts.initiatedLimit;

/** Bez 4. pádu od modelu věta tvar nepotřebuje: jméno stojí samo za popiskem. */
const recipientLabel = ({ accusative, shown }: ProposalPerson) => (accusative === null ? forCustomerWith(shown) : { title: recipient(accusative) });

/** Komu zpráva z karty odejde (7j): avatar a „Pro Nováka“; sdílí karta staženého textu i karty termínu. */
export const recipientRow = (person: ProposalPerson) => (
  <ListRow key="recipient" leading={<Avatar kind="person" personId={person.personId} initials={person.initial} name={person.shown} size="small" />} {...recipientLabel(person)} />
);
