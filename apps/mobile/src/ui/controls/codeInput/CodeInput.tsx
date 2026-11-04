import { useState } from 'react';
import { StyleSheet, Text, TextInput, View } from 'react-native';
import { codeSizes, colors, opacity, radii, spacing, typography } from '../../theme';
import { codeCells } from './codeCells';
import { codeInputProps } from './codeInputProps';

type Props = {
  /** Co pole chce („Kód z SMS“); čte ho čtečka. */
  label: string;
  value: string;
  onChange: (code: string) => void;
  length: number;
  autoFocus?: boolean;
};

/**
 * Kód z SMS po číslicích (návrh „Kód z SMS“): políčka 44 × 56, aktivní má okraj inkoustem.
 * Píše se do jednoho skrytého pole nad políčky, takže iOS i Android nabídnou kód z SMS
 * z klávesnice a čtečka čte jedno pole s celým kódem; políčka jsou pro ni skrytá.
 */
export function CodeInput({ label, value, onChange, length, autoFocus }: Props) {
  const [focused, setFocused] = useState(false);

  return (
    <View style={styles.field}>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.row}>
        {codeCells(value, length, focused).map((cell, index) => (
          <View key={index} style={[styles.cell, cell.active && styles.active]}>
            <Text style={styles.digit}>{cell.digit}</Text>
          </View>
        ))}
      </View>
      <TextInput
        {...codeInputProps({ label, length, onChange })}
        value={value}
        onFocus={() => setFocused(true)}
        onBlur={() => setFocused(false)}
        autoFocus={autoFocus}
        style={styles.input}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  field: { alignSelf: 'flex-start' },
  row: { flexDirection: 'row', gap: spacing.sm },
  cell: {
    width: codeSizes.width,
    height: codeSizes.height,
    borderRadius: radii.tile,
    borderWidth: codeSizes.borderWidth,
    borderColor: colors.line.control,
    alignItems: 'center',
    justifyContent: 'center',
  },
  active: { borderWidth: codeSizes.activeBorderWidth, borderColor: colors.line.strong },
  digit: { ...typography.code, color: colors.text.ink },
  input: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, opacity: opacity.inputOnly },
});
