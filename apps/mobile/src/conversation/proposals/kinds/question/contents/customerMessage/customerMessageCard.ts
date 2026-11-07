import { customerOf } from '../../../../../blocks/calendar/appointmentParts';
import type { CustomerMessage, ProposalWidget } from '../../../../proposalModule';
import { proposalTexts } from '../../../../proposalTexts';

/**
 * Slova zákazníka v uvozovkách jako citát zprávy v návrhu 20a. Zkrácený text (`truncated`) dostane
 * tři tečky, ať zkrácení není bez náznaku; server je nepřidává. Mezery na konci řezu se před
 * tečkami vynechají.
 */
const quoted = ({ text, truncated }: CustomerMessage) => `„${truncated ? `${text.trimEnd()}…` : text}“`;

/**
 * Karta kdo a co chtěl (návrh 20a): v hlavičce zákazník a pod ní jeho slova jako prostý text,
 * žádný markdown ani odkaz. Jméno stojí samo jako popisek, nic se neskloňuje: krátké jméno ze
 * serveru, bez něj celé ({@link customerOf}, stejně jako u termínů). Bez jména obecný popisek.
 * Prázdný text karta vynechá a ukáže jen jméno. Text karta nezkracuje (`CardText` nemá
 * `numberOfLines`), při velkém písmu se zalomí celý.
 */
export function customerMessageCard(message: CustomerMessage): ProposalWidget {
  const title = message.customer === null ? proposalTexts.handoff.unnamed : customerOf(message);

  return {
    kind: 'card',
    content: {
      header: { icon: 'chatText', title, badge: 'waitingForYou' },
      ...(message.text === '' ? {} : { text: { body: quoted(message) } }),
    },
  };
}
