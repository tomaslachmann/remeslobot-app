import { Pressable, StyleSheet, Text, View } from 'react-native';
import { checkboxSizes, colors, opacity, radii, spacing, touchTarget, typography } from '../theme';

type Props = { label: string; checked: boolean; disabled?: boolean; onToggle: () => void };

/** Políčko přes celou šířku řádku, ať se trefí i palec v rukavici (návrh „Zaškrtávátko“). */
export function Checkbox({ label, checked, disabled = false, onToggle }: Props) {
  return (
    <Pressable
      accessibilityRole="checkbox"
      accessibilityState={{ checked, disabled }}
      disabled={disabled}
      onPress={onToggle}
      style={[styles.row, disabled && styles.disabled]}
    >
      <View style={[styles.box, checked && styles.checked]}>{checked ? <Text style={styles.tick}>✓</Text> : null}</View>
      <Text style={styles.label}>{label}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: { minHeight: touchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.ml, paddingVertical: spacing.sm },
  box: {
    width: checkboxSizes.box,
    height: checkboxSizes.box,
    borderRadius: radii.checkbox,
    borderWidth: checkboxSizes.borderWidth,
    borderColor: colors.line.checkbox,
    alignItems: 'center',
    justifyContent: 'center',
  },
  checked: { backgroundColor: colors.fill.ink, borderColor: colors.line.strong },
  tick: { ...typography.tick, color: colors.text.onInk },
  label: { ...typography.calloutStrong, flex: 1, color: colors.text.ink },
  disabled: { opacity: opacity.disabled },
});
