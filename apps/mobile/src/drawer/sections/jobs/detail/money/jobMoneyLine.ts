import { amountOf } from '@/text/figures';
import { quoteStateWord } from '../../../documents/record/quoteBadge';
import type { JobMoney } from './JobMoneyTiles';
import { jobMoneyTexts as texts } from './jobMoneyTexts';

/**
 * Peníze zakázky slovy do řádku textu (výpis zakázek a kapitoly člověka, #1526): totéž, co ukazují dlaždice v detailu
 * (`JobMoneyTiles`), jen v jedné řádce. Částky i stav jsou ze serveru, aplikace nic nepočítá ani nevybírá.
 */
export function quoteLine({ quote, currency }: JobMoney): string | undefined {
  if (quote === null) return undefined;
  const amount = quote.payable_hellers === null ? texts.noAmount : amountOf(quote.payable_hellers, currency);
  const word = quoteStateWord(quote.state);

  return [`${texts.quote.toLowerCase()} ${amount}`, word?.toLowerCase()].filter((part) => part !== undefined).join(', ');
}

/** Zaplaceno slovy; zakázka bez nabídky a bez plateb řádek nemá, ať u rozdělané poptávky nesvítí nula. */
export function paidLine({ quote, paid_hellers, currency }: JobMoney): string | undefined {
  return quote === null && paid_hellers === 0 ? undefined : `${texts.paid.toLowerCase()} ${amountOf(paid_hellers, currency)}`;
}
