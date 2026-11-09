import { messageTime } from '@/room/messages/time/messageTime';
import { roomDetails } from '@/ui/conversation/bubble/forms/room/roomStamp';
import { channelNamed } from '@/ui/conversation/channel/channelKinds';
import type { CardContent } from '@/ui/conversation/widget/kinds/card/cardContent';
import { customerOf } from '@/conversation/blocks/calendar/appointmentParts';
import type { ProposalPerson } from '@/conversation/proposals/customer/proposalPerson';
import type { CustomerMessage, ProposalWidget } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { customerQuote } from '@/conversation/proposals/customer/quote/customerQuote';

const texts = proposalTexts.handoff;

/** Slova zákazníka pro kartu: hlavička má vždycky větu pro čtečku, ať k ní jde dodat, co to je. */
type CustomerMessageContent = Pick<CardContent, 'text'> & { readonly header: NonNullable<CardContent['header']> & { readonly spoken: string } };

/**
 * Slova zákazníka jako citát. Zkrácený text (`truncated`) dostane pro oko tři tečky, server je
 * nepřidává; mezery na konci řezu se před tečkami vynechají. Čtečka tečky nepřečte, proto za citátem
 * řekne, že je zpráva zkrácená a celá je v historii (rozhodnutí zakladatele 8. 11. 2026).
 */
function words({ text, truncated }: CustomerMessage): NonNullable<CardContent['text']> {
  if (!truncated) return { body: customerQuote(text) };
  const cut = text.trimEnd();

  // Tečka je předěl: uvozovky čtečka nečte a useknutá věta by splynula s větou Báry.
  return { body: customerQuote(`${cut}…`), spoken: `${customerQuote(cut)}. ${texts.truncated}` };
}

/**
 * Hlavička podle 20a („Novák · SMS dnes 11:02“): kanál a čas stejně jako popisek téže zprávy v historii
 * místnosti (kanál, který aplikace nezná, vynechá). Čtečka dostane stejné pořadí s čárkami místo tečky,
 * jako v bublině. TODO(#686): čas v pásmu firmy, teď je v pásmu telefonu jako v historii místnosti.
 */
function heading(message: CustomerMessage, person: ProposalPerson | null): { readonly title: string; readonly spoken: string } {
  const who = message.customer === null ? (person?.shown ?? texts.unnamed) : customerOf(message);
  const details = roomDetails({ time: messageTime(new Date(message.received_at), new Date()), channel: channelNamed(message.channel) }).map(({ label }) => label);

  return { title: `${who} · ${details.join(' ')}`, spoken: [who, ...details].join(', ') };
}

/**
 * Kdo a co chtěl (návrh 20a): v hlavičce zákazník, kanál a čas, pod ní jeho slova jako prostý text,
 * žádný markdown ani odkaz. Jméno stojí samo jako popisek, nic se neskloňuje: krátké jméno ze
 * serveru, bez něj celé ({@link customerOf}, stejně jako u termínů). Bez jména popisek zákazníka návrhu
 * ({@link ProposalPerson}: identifikátor nebo skryté číslo, stejně jako na poznámce); bez místnosti obecný.
 * Prázdný text (i jen mezery) karta vynechá a ukáže jen hlavičku. Text karta nezkracuje (`CardText` nemá
 * `numberOfLines`), při velkém písmu se zalomí celý.
 */
export function customerMessageContent(message: CustomerMessage, person: ProposalPerson | null): CustomerMessageContent {
  return {
    header: { icon: 'chatText', ...heading(message, person) },
    ...(message.text.trim() === '' ? {} : { text: words(message) }),
  };
}

/** Karta kdo a co chtěl sama o sobě, když vedle ní není co ukázat. */
export function customerMessageCard(message: CustomerMessage, person: ProposalPerson | null): ProposalWidget {
  return { kind: 'card', content: customerMessageContent(message, person) };
}
