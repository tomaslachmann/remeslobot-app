import { Children, Fragment, type ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { dividerLooks, type DividerLookName } from './dividerLooks';

type Props = {
  /** Vzhled oddělovače z registru `dividerLooks`. */
  look: DividerLookName;
  /** Řádky; každý si vykreslí sám sebe. */
  children: ReactNode;
};

/**
 * Řádky pod sebou a mezi nimi oddělovač (řádky karty widgetu, skupina řádků v Šuplíku).
 * Jedna implementace pro oba; vzhled linky bere z registru, podle místa se nevětví.
 */
export function DividedRows({ look, children }: Props) {
  const { line, inset } = dividerLooks[look];

  return Children.toArray(children).map((child, index) => (
    <Fragment key={index}>
      {index > 0 ? <View style={[styles.divider, { marginHorizontal: inset, backgroundColor: line }]} /> : null}
      {child}
    </Fragment>
  ));
}

const styles = StyleSheet.create({ divider: { height: 1 } });
