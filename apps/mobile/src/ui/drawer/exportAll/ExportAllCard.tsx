import { StyleSheet, Text, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { Icon } from '@/ui/icon/Icon';
import { colors, drawerSizes, radii, spacing, typography } from '@/ui/theme';

type Props = {
  /** Ťuknutí na tlačítko: stáhnout celý Šuplík, nebo export připravit znovu. */
  onDownload: () => void;
  /** Export se připravuje nebo stahuje: tlačítko ukáže „pracuju“. */
  busy?: boolean | undefined;
  disabled?: boolean | undefined;
  /** Stav exportu místo věty „kdykoli, bez podmínek“. */
  status?: string | undefined;
  /** Popisek tlačítka, když ťuknutí nestahuje („Připravit znovu“). */
  action?: string | undefined;
};

/**
 * Odnes si všechno (návrh „Odnes si všechno“): export celého Šuplíku na konci jeho domovské
 * stránky. Šedý podklad, linková ikona a outline tlačítko S „Stáhnout“.
 */
export function ExportAllCard({ onDownload, busy = false, disabled = false, status = 'kdykoli, bez podmínek', action = 'Stáhnout' }: Props) {
  return (
    <View style={styles.card}>
      <Icon name="downloadLine" size={drawerSizes.exportIconSize} tint={colors.text.ink} />
      <View style={styles.texts}>
        <Text style={styles.title}>Odnes si všechno</Text>
        <Text style={styles.subtitle}>{status}</Text>
      </View>
      <Button label={action} variant="outline" size="S" busy={busy} disabled={disabled} onPress={onDownload} />
    </View>
  );
}

const styles = StyleSheet.create({
  card: {
    flexDirection: 'row',
    // Při největším písmu tlačítko spadne pod text, místo aby ho stlačilo.
    flexWrap: 'wrap',
    alignItems: 'center',
    gap: spacing.ml,
    paddingVertical: spacing.ml,
    paddingHorizontal: spacing.l,
    borderRadius: radii.panel,
    backgroundColor: colors.fill.surfaceSoft,
  },
  texts: { flexGrow: 1, flexShrink: 1, flexBasis: 140 },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  subtitle: { ...typography.footnote, color: colors.text.gray },
});
