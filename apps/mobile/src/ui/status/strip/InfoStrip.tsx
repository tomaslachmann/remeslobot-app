import { StyleSheet, Text, View } from 'react-native';
import { colors, radii, spacing, typography } from '../../theme';
import { stripKinds, type StripKindName } from './stripKinds';

type Props = { kind: StripKindName; message: string };

/**
 * Proužek s informací (návrh „Stavy a odznaky“), např. „Nejsi online. Ukazuju poslední
 * stav.“ Celá věta, žádné zkracování; čtečka ho přečte jako text.
 */
export function InfoStrip({ kind, message }: Props) {
  // TODO(#437): `accessibilityLiveRegion` umí jen Android. Na iOS ohlásit upozornění sdíleným
  // `useAnnouncement` z #437 (ui/accessibility), řízeno polem registru; druhý hook nevznikne.
  return (
    <View accessibilityLiveRegion={stripKinds[kind].liveRegion} style={[styles.strip, { backgroundColor: stripKinds[kind].background }]}>
      {/* TODO(#423): ikona proužku v barvě stripKinds[kind].icon podle návrhu. */}
      <Text style={styles.message}>{message}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  strip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.sm,
    paddingVertical: spacing.sm,
    paddingHorizontal: spacing.m,
    borderRadius: radii.field,
  },
  message: { ...typography.footnote, flex: 1, color: colors.text.inkSoft },
});
