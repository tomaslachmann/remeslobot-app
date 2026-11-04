import { ActivityIndicator, Pressable, StyleSheet, Text } from 'react-native';
import { controlSizes, radii, spacing, touchTarget } from '../theme';
import { buttonVariants, type ButtonVariantName } from './buttonVariants';

type Props = { label: string; onPress: () => void; variant?: ButtonVariantName; disabled?: boolean; busy?: boolean };

/** Tlačítko velikosti L (52 b, plně zaoblené) ve variantě z registru `buttonVariants`. */
export function Button({ label, onPress, variant = 'primary', disabled = false, busy = false }: Props) {
  const looks = buttonVariants[variant];
  const inactive = disabled || busy;
  const lookOf = (pressed: boolean) => (inactive ? looks.disabled : pressed ? looks.pressed : looks.idle);

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ disabled: inactive, busy }}
      disabled={inactive}
      onPress={onPress}
      style={({ pressed }) => [styles.button, { backgroundColor: lookOf(pressed).background }]}
    >
      {({ pressed }) =>
        busy ? <ActivityIndicator color={lookOf(pressed).label} /> : <Text style={[styles.label, { color: lookOf(pressed).label }]}>{label}</Text>
      }
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: {
    minHeight: touchTarget,
    borderRadius: radii.pill,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: controlSizes.L.paddingHorizontal,
    paddingVertical: spacing.sm,
  },
  label: { fontSize: controlSizes.L.fontSize, fontWeight: '600', textAlign: 'center' },
});
