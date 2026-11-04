import type { ReactNode } from 'react';
import { Pressable, StyleSheet, Text } from 'react-native';
import { colors, opacity, spacing, touchTarget, typography } from '../../theme';

type Props = {
  label: string;
  /** Role pro čtečku: souhlas je zaškrtávátko, nastavení přepínač. */
  role: 'checkbox' | 'switch';
  checked: boolean;
  disabled: boolean;
  onToggle: () => void;
  /** Prvek vlevo od textu (zaškrtávátko) nebo vpravo (přepínač). */
  leading?: ReactNode;
  trailing?: ReactNode;
};

/**
 * Řádek s volbou zapnuto/vypnuto přes celou šířku, ať se trefí i palec v rukavici. Ťuká se
 * na celý řádek a čtečka ho čte jako jeden prvek s textem a stavem.
 */
export function ToggleRow({ label, role, checked, disabled, onToggle, leading, trailing }: Props) {
  return (
    <Pressable
      accessibilityRole={role}
      accessibilityLabel={label}
      accessibilityState={{ checked, disabled }}
      disabled={disabled}
      onPress={onToggle}
      style={[styles.row, disabled && styles.disabled]}
    >
      {leading}
      <Text style={styles.label}>{label}</Text>
      {trailing}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: { minHeight: touchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.ml, paddingVertical: spacing.sm },
  label: { ...typography.calloutStrong, flex: 1, color: colors.text.ink },
  disabled: { opacity: opacity.disabled },
});
