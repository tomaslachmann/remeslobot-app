import { StyleSheet, Text } from 'react-native';
import { colors, typography } from '../../../../theme';
import type { TrailingKind } from '../trailingKind';

/** Hodnota šedým textem vpravo („za 2 dny“). */
export const valueTrailing: TrailingKind<{ readonly text: string }> = {
  render: ({ text }) => <Text style={styles.value}>{text}</Text>,
  spoken: ({ text }) => text,
};

const styles = StyleSheet.create({ value: { ...typography.footnote, color: colors.text.gray } });
