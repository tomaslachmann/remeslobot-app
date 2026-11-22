import { StyleSheet, Text, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { Badge } from '@/ui/status/badge/Badge';
import { colors, spacing, typography, widgetSizes } from '@/ui/theme';
import type { CardContent } from './cardContent';

/**
 * Hlavička karty: ikona, název a odznak stavu vpravo. Když se při velkém písmu vedle sebe nevejdou,
 * odznak jde na další řádek a název se případně zalomí. `heading` má jen `flexGrow`, schválně bez
 * `flexShrink`: jediné dítě s obojím dostane v Yoze základ 0, řádek by se nikdy nezalomil a odznak by
 * název zmáčkl na nulu. Širší než řádek být nemůže, Yoga mu základ měří nejvýš na šířku rodiče.
 * `spoken`: co místo názvu řekne čtečka. Poznámka (`note`, „z kalendáře“) stojí za názvem vpravo
 * a čtečka ji přečte po něm.
 */
export function CardHeader({ icon, title, badge, spoken, note }: NonNullable<CardContent['header']>) {
  return (
    <View style={styles.header}>
      <View style={styles.heading}>
        {icon ? <Icon name={icon} size={widgetSizes.headerIconSize} tint={colors.text.ink} /> : null}
        <Text accessible={spoken ? true : undefined} accessibilityLabel={spoken} style={styles.title}>
          {title}
        </Text>
      </View>
      {note ? <Text style={styles.note}>{note}</Text> : null}
      {badge ? <Badge kind={badge} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  header: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    alignItems: 'center',
    gap: spacing.s,
    paddingTop: spacing.ml,
    paddingHorizontal: spacing.l,
    paddingBottom: spacing.xs,
  },
  heading: { flexDirection: 'row', alignItems: 'center', gap: spacing.s, flexGrow: 1 },
  title: { ...typography.choice, flexShrink: 1, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
