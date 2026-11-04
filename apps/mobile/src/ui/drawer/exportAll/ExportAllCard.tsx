import { StyleSheet, Text, View } from 'react-native';
import { Button } from '../../controls/button/Button';
import { Icon } from '../../icon/Icon';
import { colors, drawerSizes, radii, spacing, typography } from '../../theme';

type Props = {
  /** Stáhnout celý Šuplík. */
  onDownload: () => void;
  /** Export se připravuje: tlačítko ukáže „pracuju“. */
  busy?: boolean;
};

/**
 * Odnes si všechno (návrh „Odnes si všechno“): export celého Šuplíku na konci jeho domovské
 * stránky. Šedý podklad, linková ikona a outline tlačítko S „Stáhnout“.
 */
export function ExportAllCard({ onDownload, busy = false }: Props) {
  return (
    <View style={styles.card}>
      <Icon name="downloadLine" size={drawerSizes.exportIconSize} tint={colors.text.ink} />
      <View style={styles.texts}>
        <Text style={styles.title}>Odnes si všechno</Text>
        <Text style={styles.subtitle}>kdykoli, bez podmínek</Text>
      </View>
      <Button label="Stáhnout" variant="outline" size="S" busy={busy} onPress={onDownload} />
    </View>
  );
}

const styles = StyleSheet.create({
  card: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.ml,
    paddingVertical: spacing.ml,
    paddingHorizontal: spacing.l,
    borderRadius: radii.panel,
    backgroundColor: colors.fill.surfaceSoft,
  },
  texts: { flex: 1 },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  subtitle: { ...typography.footnote, color: colors.text.gray },
});
