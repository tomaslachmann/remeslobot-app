import { Children, Fragment, type ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { colors, radii, spacing } from '../../theme';

/**
 * Skupina řádků v kartě s linkou (seznam, dny, deník, ceník) jako na obrazovkách Šuplíku
 * 11d až 11i (rozhodnutí manažera k #427): zaoblení 20, mezi řádky oddělovač v barvě linky
 * odsazený 16 od obou okrajů. Řádky si vykreslí každý sám.
 */
export function RowGroup({ children }: { children: ReactNode }) {
  return (
    <View style={styles.group}>
      {Children.toArray(children).map((child, index) => (
        <Fragment key={index}>
          {index > 0 ? <View style={styles.separator} /> : null}
          {child}
        </Fragment>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  group: { borderWidth: 1, borderColor: colors.line.divider, borderRadius: radii.panel, overflow: 'hidden', backgroundColor: colors.fill.paper },
  separator: { height: 1, marginHorizontal: spacing.l, backgroundColor: colors.line.divider },
});
