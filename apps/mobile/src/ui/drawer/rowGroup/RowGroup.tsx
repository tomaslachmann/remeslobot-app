import { Children, Fragment, type ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { colors, radii } from '../../theme';

/**
 * Skupina řádků v kartě s linkou (seznam, dny, deník, ceník): mezi řádky tenký oddělovač,
 * zaoblení skupiny 22. Řádky si vykreslí každý sám.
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
  group: { borderWidth: 1, borderColor: colors.line.divider, borderRadius: radii.group, overflow: 'hidden', backgroundColor: colors.fill.paper },
  separator: { height: 1, backgroundColor: colors.line.row },
});
