import { Pressable, StyleSheet, Text, View } from 'react-native';
import { colors, touch } from './theme';

type Props = { label: string; checked: boolean; disabled?: boolean; onToggle: () => void };

/** Políčko přes celou šířku řádku, ať se trefí i palec v rukavici. */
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
  row: { minHeight: touch.minHeight, flexDirection: 'row', alignItems: 'center', gap: 14, paddingVertical: 10 },
  box: { width: 28, height: 28, borderRadius: 8, borderWidth: 2, borderColor: colors.border, alignItems: 'center', justifyContent: 'center' },
  checked: { backgroundColor: colors.text, borderColor: colors.text },
  tick: { color: colors.surface, fontSize: 18, fontWeight: '700' },
  label: { flex: 1, fontSize: 17, color: colors.text },
  disabled: { opacity: 0.5 },
});
