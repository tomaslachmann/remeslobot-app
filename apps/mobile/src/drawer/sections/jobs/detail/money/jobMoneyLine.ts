import { amountOf } from '@/text/figures';
import { drawerTexts } from '../../../../drawerTexts';
import { quoteStateWord } from '../../../documents/record/quoteBadge';
import { mutedNote, quotedDay } from '../../row/jobNotes';
import type { JobMoney } from './JobMoneyTiles';
import { jobMoneyTexts as texts } from './jobMoneyTexts';

/** Zákazník na nabídku nenapsal (ztlumená karta): kdy odešla a dnešek firmy kvůli roku. */
type Unanswered = { since: string | null; today: string | null };

/**
 * Jediný řádek o nabídce zakázky pro výpis zakázek i kapitoly člověka (#1526; zakladatel 23. 12. 2026: „Jeden řádek
 * s částkou i stavem“): částka a slovo stavu, u odeslané bez odpovědi i den odeslání. Částky i stav jsou ze serveru,
 * aplikace nic nepočítá ani nevybírá.
 */
export function quoteLine({ quote, currency }: JobMoney, unanswered?: Unanswered): string | undefined {
  if (quote === null) return undefined;
  const amount = `${texts.quote.toLowerCase()} ${quote.payable_hellers === null ? texts.noAmount : amountOf(quote.payable_hellers, currency)}`;
  const word = quoteStateWord(quote.state)?.toLowerCase();
  if (word === undefined) return amount;
  if (unanswered === undefined || quote.state !== 'sent') return `${amount}, ${word}`;
  const sent = unanswered.since === null ? word : `${word} ${quotedDay(unanswered.since, unanswered.today)}`;

  return `${amount} · ${sent}, ${drawerTexts.jobs.muted.unanswered}`;
}

/**
 * Řádky karty zakázky o nabídce: `offer` do podtitulu, `note` pod něj u ztlumené karty (`muted`). Druhý řádek odpadá,
 * jen když `offer` sám mluví o nabídce, na kterou se čeká (odeslaná nebo propadlá). Jiný stav (třeba přijatá
 * s nezodpovězenými vícepracemi) by zamlčel, proč je karta šedá.
 */
export function cardQuoteLines(money: JobMoney | null, muted?: Unanswered): { offer: string | undefined; note: readonly string[] | null } {
  const offer = money === null ? undefined : quoteLine(money, muted);
  const state = money?.quote?.state;
  const waiting = state === 'sent' || state === 'lapsed';

  return { offer, note: muted === undefined || waiting ? null : mutedNote(muted.since, muted.today) };
}

/** Zaplaceno slovy; dokud nic nepřišlo, řádek o tom mlčí (zakladatel 23. 12. 2026: „ukázat až když něco přijde“). */
export function paidLine({ paid_hellers, currency }: JobMoney): string | undefined {
  return paid_hellers > 0 ? `${texts.paid.toLowerCase()} ${amountOf(paid_hellers, currency)}` : undefined;
}
