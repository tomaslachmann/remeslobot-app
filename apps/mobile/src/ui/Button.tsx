import { ActivityIndicator, Pressable, StyleSheet, Text } from 'react-native';
import { colors, touch } from './theme';

type Variant = 'primary' | 'secondary';

type Props = { label: string; onPress: () => void; variant?: Variant; disabled?: boolean; busy?: boolean };

export function Button({ label, onPress, variant = 'primary', disabled = false, busy = false }: Props) {
  const look = looks[variant];
  const inactive = disabled || busy;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ disabled: inactive, busy }}
      disabled={inactive}
      onPress={onPress}
      style={({ pressed }) => [styles.button, look.button, inactive && styles.inactive, pressed && styles.pressed]}
    >
      {busy ? <ActivityIndicator color={look.label.color} /> : <Text style={[styles.label, look.label]}>{label}</Text>}
    </Pressable>
  );
}

const looks = {
  primary: StyleSheet.create({ button: { backgroundColor: colors.text }, label: { color: colors.surface } }),
  secondary: StyleSheet.create({ button: { backgroundColor: colors.subtle }, label: { color: colors.text } }),
} satisfies Record<Variant, unknown>;

const styles = StyleSheet.create({
  button: { minHeight: touch.minHeight, borderRadius: touch.radius, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 24, paddingVertical: 14 },
  label: { fontSize: 17, fontWeight: '600', textAlign: 'center' },
  inactive: { backgroundColor: colors.disabled },
  pressed: { opacity: 0.8 },
});
