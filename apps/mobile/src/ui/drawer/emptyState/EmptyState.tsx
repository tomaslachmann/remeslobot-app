import { StyleSheet, Text, View } from 'react-native';
import { colors, drawerSizes, radii, spacing, typography } from '../../theme';

type Props = {
  /** Co v části chybí („Ceník je zatím prázdný“). */
  title: string;
  /** Věta Báry, jak se část naplní. */
  message: string;
};

/**
 * Prázdný stav části Šuplíku (návrh „Prázdný stav“): Bára řekne, jak se část naplní. Bez
 * ilustrace, jen čárkovaný okraj. Čtečka přečte nadpis i větu jako jeden celek.
 */
export function EmptyState({ title, message }: Props) {
  return (
    <View accessible accessibilityLabel={`${title}. ${message}`} style={styles.box}>
      <Text style={styles.title}>{title}</Text>
      <Text style={styles.message}>{message}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  box: {
    alignItems: 'flex-start',
    gap: spacing.xs,
    paddingVertical: drawerSizes.emptyPaddingVertical,
    paddingHorizontal: spacing.xl,
    borderWidth: 1,
    borderStyle: 'dashed',
    borderColor: colors.line.empty,
    borderRadius: radii.panel,
  },
  title: { ...typography.sectionTitle, color: colors.text.ink },
  message: { ...typography.subhead, color: colors.text.inkSoft },
});
