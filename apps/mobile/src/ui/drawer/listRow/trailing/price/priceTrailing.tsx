import { StyleSheet, Text } from 'react-native';
import { colors, typography } from '@/ui/theme';
import type { TrailingKind } from '@/ui/drawer/listRow/trailing/trailingKind';

/** Částka inkoustem vpravo, bez stavu (položka faktury ve widgetu „8 400“, návrh „Widget“). */
export const priceTrailing: TrailingKind<{ readonly price: string }> = {
  render: ({ price }) => <Text style={styles.price}>{price}</Text>,
  spoken: ({ price }) => price,
};

const styles = StyleSheet.create({ price: { ...typography.rowPrice, color: colors.text.ink } });
