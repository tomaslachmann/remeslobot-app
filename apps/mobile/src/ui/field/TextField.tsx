import { useState } from 'react';
import { StyleSheet, Text, TextInput, View, type TextInputProps } from 'react-native';
import { colors, fieldSizes, radii, spacing, typography } from '../theme';

type Props = TextInputProps & { label: string };

/**
 * Pole z návrhu („Pole“): 56 b, prázdné s jemným okrajem, aktivní s inkoustovým. Stav chyby
 * a vyplněné pole přidá ticket ovládání (#423).
 */
export function TextField({ label, onFocus, onBlur, ...input }: Props) {
  const [focused, setFocused] = useState(false);

  return (
    <View style={styles.field}>
      <Text style={styles.label}>{label}</Text>
      <TextInput
        accessibilityLabel={label}
        placeholderTextColor={colors.text.gray}
        style={[styles.input, focused && styles.focused]}
        {...input}
        onFocus={(event) => {
          setFocused(true);
          onFocus?.(event);
        }}
        onBlur={(event) => {
          setFocused(false);
          onBlur?.(event);
        }}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  field: { gap: spacing.xs },
  label: { ...typography.footnote, color: colors.text.gray },
  input: {
    minHeight: fieldSizes.height,
    borderRadius: radii.field,
    borderWidth: fieldSizes.borderWidth,
    borderColor: colors.line.control,
    paddingHorizontal: spacing.l,
    fontSize: typography.control.fontSize,
    fontWeight: typography.control.fontWeight,
    color: colors.text.ink,
  },
  focused: { borderWidth: fieldSizes.focusedBorderWidth, borderColor: colors.line.strong },
});
