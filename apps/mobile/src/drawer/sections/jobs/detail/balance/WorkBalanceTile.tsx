import { StyleSheet, Text, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { AmountText } from '@/ui/text/AmountText';
import { colors, spacing, typography } from '@/ui/theme';
import type { Job } from '../useJob';
import { workBalanceTexts as texts } from './workBalanceTexts';

export type WorkBalance = NonNullable<Job['work_balance']>;

/** Věta pod výsledkem: proč je výsledek, jaký je (nic nevyfakturováno, záporný, bez nákladů); jinak žádná. */
function verdictOf(balance: WorkBalance): string | undefined {
  if (balance.nothing_invoiced && balance.costs_hellers > 0) return texts.nothingInvoiced;
  if (balance.remaining_hellers < 0) return texts.negative;
  if (balance.costs_hellers === 0 && balance.other_currencies.length === 0 && balance.gaps.length === 0) return texts.noCosts;

  return undefined;
}

/** „Výsledek je neúplný: 2 náklady nemají jistou částku a do výpočtu nevešly; …“; bez rozpisu jen první věta. */
function incompleteMessage({ gaps }: WorkBalance): string {
  return gaps.length === 0 ? `${texts.incomplete}.` : `${texts.incomplete}: ${gaps.map(({ kind, count }) => texts.gap(kind, count)).join('; ')}.`;
}

/**
 * Dlaždice „Zbývá na práci“ v detailu zakázky (#1548): výsledek velkou částkou, pod ním vyfakturováno a náklady,
 * náklady v jiných měnách zvlášť a, když je výsledek neúplný, slovy co chybí (nejen barvou). Všechny částky jsou
 * ze serveru, aplikace nic nepočítá. Čtečka přečte výsledek jednou větou, pak řádky.
 */
export function WorkBalanceTile({ balance }: { balance: WorkBalance }) {
  const money = (hellers: number) => amountOf(hellers, balance.currency);
  const verdict = verdictOf(balance);
  const basis = texts.basis[balance.basis];

  return (
    <View style={styles.tile}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <View accessible accessibilityLabel={[texts.title, money(balance.remaining_hellers), verdict].filter(Boolean).join(', ')} style={styles.result}>
        <AmountText style={styles.total}>{money(balance.remaining_hellers)}</AmountText>
        {verdict === undefined ? null : <Text style={styles.note}>{verdict}</Text>}
      </View>
      <RowGroup>
        <ListRow title={texts.invoiced} trailing={{ kind: 'value', text: money(balance.invoiced_hellers) }} />
        <ListRow title={texts.costs} trailing={{ kind: 'value', text: money(balance.costs_hellers) }} />
        {balance.other_currencies.map(({ currency, costs_hellers }) => (
          <ListRow key={currency} title={texts.otherCurrency.title(currency)} subtitle={texts.otherCurrency.note} trailing={{ kind: 'value', text: amountOf(costs_hellers, currency) }} />
        ))}
      </RowGroup>
      {balance.complete ? null : <InfoStrip kind="warning" message={incompleteMessage(balance)} />}
      <Text style={styles.note}>{[basis, texts.disclaimer].filter(Boolean).join(' ')}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  tile: { gap: spacing.m },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  result: { gap: spacing.xxs },
  total: { ...typography.display, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
