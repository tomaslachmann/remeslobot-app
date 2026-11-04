import { StyleSheet, Text, View } from 'react-native';
import { Icon } from '../../icon/Icon';
import { badgeSizes, radii, textColorStyle, typography } from '../../theme';
import { badgeKinds, type BadgeKindName } from './badgeKinds';

type Props = { kind: BadgeKindName };

/**
 * Odznak stavu (návrh „Stavy a odznaky“): ikona a slovo na barevném podkladu z registru
 * `badgeKinds`. Slovo je vždy vidět; s velkým písmem odznak roste, nic se nezkracuje.
 */
export function Badge({ kind }: Props) {
  const { label, icon, look } = badgeKinds[kind];

  return (
    <View style={[styles.badge, { backgroundColor: look.background }]}>
      {icon ? <Icon name={icon} size={badgeSizes.iconSize} tint={look.foreground} /> : null}
      <Text style={[styles.label, textColorStyle(look.foreground)]}>{label}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  badge: {
    alignSelf: 'flex-start',
    flexDirection: 'row',
    alignItems: 'center',
    minHeight: badgeSizes.height,
    paddingHorizontal: badgeSizes.paddingHorizontal,
    gap: badgeSizes.gap,
    borderRadius: radii.pill,
  },
  label: typography.caption,
});
