import { StyleSheet, Text, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { badgeKinds } from '@/ui/status/badge/badgeKinds';
import { colors, radii, spacing, typography } from '@/ui/theme';
import { quoteBadge } from '../../../documents/record/quoteBadge';
import type { Job } from '../useJob';
import { jobMoneyTexts as texts } from './jobMoneyTexts';

export type JobMoney = NonNullable<Job['money']>;

/**
 * Dlaždice „Nabídka“ a „Zaplaceno“ pod hlavičkou detailu zakázky (#1526, návrh 25b), vedle sebe. Obojí je ze serveru
 * (`money`, jen vlastník), aplikace nic nepočítá ani nevybírá: nabídka je ta, kterou server poslal, a pod částkou je
 * slovy její stav, ať odmítnutá nebo stažená nevypadá jako platná; slovo je slovo odznaku nabídky (`quoteBadge`), stejné
 * jako u téže nabídky v dokladech níž na stránce. Dokud žádná nabídka neodešla, je tu jen „Zaplaceno“.
 * Čtečka přečte každou dlaždici jednou větou.
 */
export function JobMoneyTiles({ money }: { money: JobMoney }) {
  const { quote } = money;

  return (
    <View style={styles.tiles}>
      {quote === null ? null : <Tile label={texts.quote} value={quote.payable_hellers === null ? texts.noAmount : amountOf(quote.payable_hellers, money.currency)} note={stateWord(quote.state)} />}
      <Tile label={texts.paid} value={amountOf(money.paid_hellers, money.currency)} />
    </View>
  );
}

/** Slovo stavu nabídky podle odznaku z dokladů; stav, který aplikace nezná (novější server), slovo nemá. */
function stateWord(state: string): string | undefined {
  const badge = quoteBadge(state, false);

  return badge === undefined ? undefined : badgeKinds[badge].label;
}

function Tile({ label, value, note }: { label: string; value: string; note?: string | undefined }) {
  return (
    <View accessible accessibilityLabel={[label, value, note].filter((part) => part !== undefined).join(', ')} style={styles.tile}>
      <Text style={styles.label}>{label}</Text>
      <Text style={styles.value}>{value}</Text>
      {note === undefined ? null : <Text style={styles.label}>{note}</Text>}
    </View>
  );
}

const styles = StyleSheet.create({
  tiles: { flexDirection: 'row', gap: spacing.s },
  tile: { flex: 1, gap: spacing.xxs, paddingVertical: spacing.m, paddingHorizontal: spacing.m, borderRadius: radii.drawerTile, backgroundColor: colors.fill.surfaceSoft },
  label: { ...typography.note, color: colors.text.gray },
  value: { ...typography.total, color: colors.text.ink },
});
