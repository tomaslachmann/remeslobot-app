import { StyleSheet, Text, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { AmountText } from '@/ui/text/AmountText';
import { colors, radii, spacing, typography } from '@/ui/theme';
import { quoteStateWord } from '../../../documents/record/quoteBadge';
import type { Job } from '../useJob';
import { jobMoneyTexts as texts } from './jobMoneyTexts';

export type JobMoney = NonNullable<Job['money']>;

/**
 * Dlaždice „Nabídka“ a „Zaplaceno“ pod hlavičkou detailu zakázky (#1526, návrh 25b), vedle sebe (při velkém písmu pod sebou). Obojí je ze serveru
 * (`money`, jen vlastník), aplikace nic nepočítá ani nevybírá: nabídka je ta, kterou server poslal, a pod částkou je
 * slovy její stav, ať odmítnutá nebo stažená nevypadá jako platná; slovo je slovo odznaku nabídky (`quoteStateWord`), stejné
 * jako u téže nabídky v dokladech níž na stránce. Dokud žádná nabídka neodešla, je tu jen „Zaplaceno“.
 * Čtečka přečte každou dlaždici jednou větou.
 */
export function JobMoneyTiles({ money }: { money: JobMoney }) {
  const { quote } = money;
  const stacked = useLargeText();

  return (
    <View style={stacked ? styles.stacked : styles.tiles}>
      {quote === null ? null : <Tile wide={!stacked} label={texts.quote} value={quote.payable_hellers === null ? texts.noAmount : amountOf(quote.payable_hellers, money.currency)} note={quoteStateWord(quote.state)} />}
      <Tile wide={!stacked} label={texts.paid} value={amountOf(money.paid_hellers, money.currency)} />
    </View>
  );
}

function Tile({ label, value, note, wide }: { label: string; value: string; note?: string | undefined; wide: boolean }) {
  return (
    <View accessible accessibilityLabel={[label, value, note].filter((part) => part !== undefined).join(', ')} style={[styles.tile, wide && styles.share]}>
      <Text style={styles.label}>{label}</Text>
      <AmountText style={styles.value}>{value}</AmountText>
      {note === undefined ? null : <Text style={styles.label}>{note}</Text>}
    </View>
  );
}

const styles = StyleSheet.create({
  tiles: { flexDirection: 'row', gap: spacing.s },
  stacked: { gap: spacing.s },
  share: { flex: 1 },
  tile: { gap: spacing.xxs, paddingVertical: spacing.m, paddingHorizontal: spacing.m, borderRadius: radii.drawerTile, backgroundColor: colors.fill.surfaceSoft },
  label: { ...typography.note, color: colors.text.gray },
  value: { ...typography.total, color: colors.text.ink },
});
