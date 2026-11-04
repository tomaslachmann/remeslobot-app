import { StyleSheet, View } from 'react-native';
import { Icon } from '../../icon/Icon';
import type { IconName } from '../../icon/icons';
import { drawerSizes, radii } from '../../theme';
import { categoryKinds, type CategoryName } from './categoryKinds';

type Props = {
  category: CategoryName;
  /** Jiná ikona v barvě kategorie (banka v systému, hodiny u práce); jinak ikona kategorie. */
  icon?: IconName;
};

/**
 * Dlaždice kategorie 40 vlevo v řádku seznamu (návrh „Řádek seznamu a dlaždice“): ikona na
 * podkladu v barvě kategorie. Je to ozdoba vedle názvu řádku, čtečka ji přeskočí.
 */
export function CategoryTile({ category, icon }: Props) {
  const kind = categoryKinds[category];

  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={[styles.tile, { backgroundColor: kind.look.background }]}>
      <Icon name={icon ?? kind.icon} size={drawerSizes.categoryTile.iconSize} tint={kind.look.foreground} />
    </View>
  );
}

const styles = StyleSheet.create({
  tile: {
    width: drawerSizes.categoryTile.size,
    height: drawerSizes.categoryTile.size,
    borderRadius: radii.smallTile,
    alignItems: 'center',
    justifyContent: 'center',
  },
});
