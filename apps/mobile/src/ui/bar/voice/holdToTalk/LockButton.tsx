import { Pressable, StyleSheet } from 'react-native';
import { Icon } from '../../../icon/Icon';
import { barSizes, colors, opacity, radii, shadows } from '../../../theme';

type Props = { onPress: () => void; disabled?: boolean };

/**
 * Zámek nahrávání nad mikrofonem (návrh „3 · Drž a mluv“): zámek a šipka nahoru. Přetažení
 * nahoru řeší #282; tady je to viditelné tlačítko, které jde i ťuknout a přečíst.
 */
export function LockButton({ onPress, disabled = false }: Props) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel="Zamknout nahrávání"
      accessibilityState={{ disabled }}
      disabled={disabled}
      onPress={onPress}
      style={[styles.lock, disabled && styles.disabled]}
    >
      <Icon name="lock" size={barSizes.lock.iconSize} tint={colors.text.ink} />
      <Icon name="caretUp" size={barSizes.lock.caretSize} tint={colors.text.gray} />
    </Pressable>
  );
}

const styles = StyleSheet.create({
  lock: {
    width: barSizes.lock.width,
    height: barSizes.lock.height,
    marginEnd: barSizes.lock.inset,
    borderRadius: radii.pill,
    backgroundColor: colors.fill.paperOnGlow,
    boxShadow: [shadows.lock],
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingTop: barSizes.lock.paddingTop,
    paddingBottom: barSizes.lock.paddingBottom,
  },
  disabled: { opacity: opacity.disabled },
});
