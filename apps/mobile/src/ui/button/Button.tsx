import { ActivityIndicator, Pressable, StyleSheet, Text } from 'react-native';
import { controlSizes, radii, spacing, touchTarget, typography } from '../theme';
import { buttonLook } from './buttonLook';
import { buttonVariants, type ButtonVariantName } from './buttonVariants';

type Props = { label: string; onPress: () => void; variant?: ButtonVariantName; disabled?: boolean; busy?: boolean };

/** Tlačítko velikosti L (52 b, plně zaoblené) ve variantě z registru `buttonVariants`. */
export function Button({ label, onPress, variant = 'primary', disabled = false, busy = false }: Props) {
  const lookOf = (pressed: boolean) => buttonLook(buttonVariants[variant], { disabled, busy, pressed });

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ disabled, busy }}
      disabled={disabled || busy}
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
  label: { ...typography.control, textAlign: 'center' },
});
