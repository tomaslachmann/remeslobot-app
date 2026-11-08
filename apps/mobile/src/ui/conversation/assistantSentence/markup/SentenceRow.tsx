import type { ReactNode } from 'react';
import { StyleSheet, useWindowDimensions, View } from 'react-native';
import { sentenceSizes, typography } from '@/ui/theme';

type Props = {
  /** Značka seznamu v prvním sloupci; text pod ní neleze, ať je vidět, kde bod začíná. */
  mark: ReactNode;
  children: ReactNode;
};

/** Řádek věty Báry. Mezera i výška rostou se systémovým písmem, nic se nezkracuje. */
export function SentenceRow({ mark, children }: Props) {
  const { fontScale } = useWindowDimensions();

  return (
    <View style={[styles.row, { columnGap: sentenceSizes.wordGap * fontScale, minHeight: typography.sentence.lineHeight * fontScale }]}>
      {mark}
      <View style={styles.content}>{children}</View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row' },
  content: { flex: 1 },
});
