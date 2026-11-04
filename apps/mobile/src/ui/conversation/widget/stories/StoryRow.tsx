import { StyleSheet, Text, View } from 'react-native';
import { Icon } from '../../../icon/Icon';
import type { IconName } from '../../../icon/icons';
import { colors, spacing, textColorStyle, typography, type ColorPair } from '../../../theme';

type Props = { icon: IconName; tone: ColorPair; title: string; detail: string; value: string };

// TODO(#427): jen pro příběh widgetu. Řádek seznamu s dlaždicí kategorie dodá #427; pak ho příběh použije a tenhle soubor zmizí.
/** Řádek faktury v příběhu: dlaždice 40 s ikonou, název, podrobnost a částka vpravo. */
export function StoryRow({ icon, tone, title, detail, value }: Props) {
  return (
    <View style={styles.row}>
      <View style={[styles.tile, { backgroundColor: tone.background }]}>
        <Icon name={icon} size={19} tint={tone.foreground} />
      </View>
      <View style={styles.texts}>
        <Text style={styles.title}>{title}</Text>
        <Text style={styles.detail}>{detail}</Text>
      </View>
      <Text style={[styles.value, textColorStyle(colors.text.ink)]}>{value}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingVertical: spacing.m, paddingHorizontal: spacing.l },
  tile: { width: 40, height: 40, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  texts: { flex: 1 },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  detail: { ...typography.footnote, color: colors.text.gray },
  value: { ...typography.control, fontWeight: '700' },
});
