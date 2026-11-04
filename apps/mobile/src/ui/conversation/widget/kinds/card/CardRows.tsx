import type { ReactElement } from 'react';
import { StyleSheet, View } from 'react-native';
import { colors, widgetSizes } from '../../../../theme';

/** Řádky karty pod sebou, mezi nimi jemný oddělovač. */
export function CardRows({ rows }: { rows: readonly ReactElement[] }) {
  return rows.map((row, index) => (
    <View key={row.key ?? index} style={index > 0 && styles.divided}>
      {row}
    </View>
  ));
}

const styles = StyleSheet.create({
  divided: { borderTopWidth: widgetSizes.borderWidth, borderTopColor: colors.line.subtle },
});
