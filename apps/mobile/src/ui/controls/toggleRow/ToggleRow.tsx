import type { ReactNode } from 'react';
import { Pressable, StyleSheet, Text } from 'react-native';
import { colors, opacity, spacing, touchTarget, typography } from '@/ui/theme';

type Props = {
  label: string;
  /** Věta, kterou čtečka řekne za názvem a stavem (co přepínač znamená, proč je neaktivní). */
  hint?: string;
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
export function ToggleRow({ label, hint, role, checked, disabled, onToggle, leading, trailing }: Props) {
  return (
    <Pressable
      accessibilityRole={role}
      accessibilityLabel={label}
      accessibilityHint={hint}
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
