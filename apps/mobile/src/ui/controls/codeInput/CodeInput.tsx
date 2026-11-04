import { useState } from 'react';
import { StyleSheet, Text, TextInput, View } from 'react-native';
import { codeSizes, colors, opacity, radii, spacing, typography } from '../../theme';
import { codeCells, codeDigits } from './codeCells';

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
 * z klávesnice a čtečka čte jedno pole s celým kódem.
 */
export function CodeInput({ label, value, onChange, length, autoFocus }: Props) {
  const [focused, setFocused] = useState(false);

  return (
    <View style={styles.row}>
      {codeCells(value, length, focused).map((cell, index) => (
        <View key={index} style={[styles.cell, cell.active && styles.active]}>
          <Text style={styles.digit}>{cell.digit}</Text>
        </View>
      ))}
      <TextInput
        accessibilityLabel={label}
        value={value}
        onChangeText={(text) => onChange(codeDigits(text, length))}
        onFocus={() => setFocused(true)}
        onBlur={() => setFocused(false)}
        keyboardType="number-pad"
        textContentType="oneTimeCode"
        autoComplete="sms-otp"
        maxLength={length}
        autoFocus={autoFocus}
        caretHidden
        style={styles.input}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', gap: spacing.s, alignSelf: 'flex-start' },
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
