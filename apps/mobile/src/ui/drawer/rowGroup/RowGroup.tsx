import type { ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { DividedRows } from '../../rows/dividedRows/DividedRows';
import { colors, radii } from '../../theme';

/**
 * Skupina řádků v kartě s linkou (seznam, dny, deník, ceník) jako na obrazovkách Šuplíku
 * 11d až 11i (rozhodnutí manažera k #427): zaoblení 20 a oddělovače vzhledu `drawer`
 * (linka odsazená 16 od obou okrajů). Řádky si vykreslí každý sám.
 */
export function RowGroup({ children }: { children: ReactNode }) {
  return (
    <View style={styles.group}>
      <DividedRows look="drawer">{children}</DividedRows>
    </View>
  );
}

const styles = StyleSheet.create({
  group: { borderWidth: 1, borderColor: colors.line.divider, borderRadius: radii.panel, overflow: 'hidden', backgroundColor: colors.fill.paper },
});
