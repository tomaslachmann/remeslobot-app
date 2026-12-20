import type { ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { renderTrailing } from '@/ui/drawer/listRow/trailing/trailingKinds';
import { drawerTexts } from '../../../drawerTexts';
import { documentDateWords } from '../documentDate';
import { quoteBadge } from '../record/quoteBadge';
import type { Quote } from './useQuote';

const texts = drawerTexts.documents.quote;

/** Nadpis nabídky: „Nabídka: Pokládka vinylu“; dokud se nenačetla, obecné „Nabídka“. */
export const quoteTitle = (quote: Quote | null): string => (quote === null ? texts.fallbackTitle : texts.title(quote.job_title));

/** Verze, kterou zákazník vidí (`revision_no`); server ji v seznamu verzí vždycky má. */
export const shownRevision = ({ revisions, revision_no }: Quote) => revisions.find((revision) => revision.revision_no === revision_no);

/**
 * Věta pod nadpisem: zákazník, částka zobrazené verze a platnost; co nabídka nemá, v ní není. Platnost slovy říká jen
 * nabídka, která ještě platí nebo propadla (`valid_until` ze serveru je u přijaté nebo stažené nabídky den, ke kterému se už nic neváže).
 */
export function quoteLead(quote: Quote, year: number): string | undefined {
  const shown = shownRevision(quote);
  const amount = shown === undefined || shown.payable_hellers === null ? null : amountOf(shown.payable_hellers, shown.currency);
  const open = quote.state === 'draft' || quote.state === 'sent';
  const validity = open && quote.valid_until !== null ? documentDateWords({ kind: quote.lapsed ? 'lapsed' : 'valid_until', day: quote.valid_until }, year) : null;
  const parts = [quote.customer_name, amount, validity].filter((part) => part !== null);

  return parts.length === 0 ? undefined : parts.join(' · ');
}

/** Stav nabídky slovem nad nadpisem (stejné slovo jako vpravo v řádku přihrádky); stav, který aplikace nezná, nic. */
export function QuoteStatus({ quote }: { quote: Quote }): ReactNode {
  const badge = quoteBadge(quote.state, quote.lapsed);

  return badge === undefined ? null : <View style={styles.status}>{renderTrailing({ kind: 'badge', badge })}</View>;
}

const styles = StyleSheet.create({ status: { flexDirection: 'row', alignItems: 'center' } });
