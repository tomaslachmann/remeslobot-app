import { StyleSheet, Text, TextInput, View, type TextInputProps } from 'react-native';
import { colors } from './theme';

type Props = TextInputProps & { label: string };

export function TextField({ label, ...input }: Props) {
  return (
    <View style={styles.field}>
      <Text style={styles.label}>{label}</Text>
      <TextInput accessibilityLabel={label} placeholderTextColor={colors.muted} style={styles.input} {...input} />
    </View>
  );
}

const styles = StyleSheet.create({
  field: { gap: 6 },
  label: { fontSize: 15, color: colors.muted },
  input: { minHeight: 64, borderRadius: 18, borderWidth: 1.5, borderColor: colors.text, paddingHorizontal: 16, fontSize: 20, fontWeight: '600', color: colors.text },
});
