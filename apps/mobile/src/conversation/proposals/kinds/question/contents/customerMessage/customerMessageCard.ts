import { customerOf } from '../../../../../blocks/calendar/appointmentParts';
import type { CardContent } from '../../../../../../ui/conversation/widget/kinds/card/cardContent';
import type { CustomerMessage, ProposalWidget } from '../../../../proposalModule';
import { proposalTexts } from '../../../../proposalTexts';
import { customerQuote } from '../customerQuote/customerQuote';

const texts = proposalTexts.handoff;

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
 * Karta kdo a co chtěl (návrh 20a): v hlavičce zákazník a pod ní jeho slova jako prostý text,
 * žádný markdown ani odkaz. Jméno stojí samo jako popisek, nic se neskloňuje: krátké jméno ze
 * serveru, bez něj celé ({@link customerOf}, stejně jako u termínů). Bez jména obecný popisek.
 * Prázdný text (i jen mezery) karta vynechá a ukáže jen jméno. Text karta nezkracuje (`CardText` nemá
 * `numberOfLines`), při velkém písmu se zalomí celý.
 * TODO(#674): kanál a čas zprávy („Novák · SMS dnes 11:02“ v 20a), výpis je zatím neposílá.
 */
export function customerMessageCard(message: CustomerMessage): ProposalWidget {
  const title = message.customer === null ? texts.unnamed : customerOf(message);

  return {
    kind: 'card',
    content: {
      header: { icon: 'chatText', title, badge: 'waitingForYou' },
      ...(message.text.trim() === '' ? {} : { text: words(message) }),
    },
  };
}
