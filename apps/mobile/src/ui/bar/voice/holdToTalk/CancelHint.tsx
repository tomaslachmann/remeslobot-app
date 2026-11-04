import { Pressable, StyleSheet, Text } from 'react-native';
import { Icon } from '../../../icon/Icon';
import { barSizes, colors, minimumTouchTarget, opacity, spacing, typography } from '../../../theme';

type Props = { onPress: () => void; disabled?: boolean };

/**
 * „‹ přetáhni a zruš“ (návrh „3 · Drž a mluv“). Tažení doleva řeší #282; tady je to viditelné
 * tlačítko Zrušit, které jde i ťuknout a čtečka ho přečte jako zrušení nahrávání.
 */
export function CancelHint({ onPress, disabled = false }: Props) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel="Zrušit nahrávání"
      accessibilityState={{ disabled }}
      disabled={disabled}
      onPress={onPress}
      style={[styles.hint, disabled && styles.disabled]}
    >
      <Icon name="back" size={barSizes.cancelCaretSize} tint={colors.text.gray} />
      <Text style={styles.label}>přetáhni a zruš</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  hint: { flex: 1, minHeight: minimumTouchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.s },
  label: { ...typography.choice, color: colors.text.gray },
  disabled: { opacity: opacity.disabled },
});
