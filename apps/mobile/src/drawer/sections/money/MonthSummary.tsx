import { StyleSheet, Text, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { AmountText } from '@/ui/text/AmountText';
import { colors, spacing, typography } from '@/ui/theme';
import type { DrawerMoney } from './MoneyContent';
import { moneyTexts } from './moneyTexts';

const texts = moneyTexts.month;

/**
 * Souhrn měsíce (návrh 10c): kolik se v něm vyfakturovalo, a pod tím zaplaceno, čeká, po splatnosti a, když nějaké
 * jsou, náklady. Částky jsou ze serveru, aplikace nic nepočítá. Čtečka přečte hlavní částku jako jednu větu.
 */
export function MonthSummary({ month }: { month: DrawerMoney['month'] }) {
  const money = (hellers: number) => amountOf(hellers, month.currency);
  const label = texts.invoiced(month.month);
  const invoices = texts.invoices(month.invoices_count);
  const lines = [
    { title: texts.paid, value: month.paid },
    { title: texts.waiting, value: month.waiting },
    { title: texts.overdue, value: month.overdue },
    ...(month.costs.count > 0 ? [{ title: texts.costs, value: month.costs.spent }] : []),
  ];

  return (
    <View style={styles.summary}>
      <View accessible accessibilityLabel={`${label}, ${money(month.invoiced)}, ${invoices}`} style={styles.head}>
        <Text style={styles.label}>{label}</Text>
        <AmountText style={styles.total}>{money(month.invoiced)}</AmountText>
        <Text style={styles.invoices}>{invoices}</Text>
      </View>
      <RowGroup>
        {lines.map(({ title, value }) => (
          <ListRow key={title} title={title} trailing={{ kind: 'value', text: money(value) }} />
        ))}
      </RowGroup>
    </View>
  );
}

const styles = StyleSheet.create({
  summary: { gap: spacing.m },
  head: { gap: spacing.xxs },
  label: { ...typography.callout, color: colors.text.inkSoft },
  total: { ...typography.display, color: colors.text.ink },
  invoices: { ...typography.footnote, color: colors.text.gray },
});
