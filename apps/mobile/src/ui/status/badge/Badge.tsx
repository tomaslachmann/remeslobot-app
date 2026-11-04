import { StyleSheet, Text, View } from 'react-native';
import { radii, typography } from '../../theme';
import { badgeKinds, type BadgeKindName } from './badgeKinds';

type Props = { kind: BadgeKindName };

/** Rozměry odznaku z návrhu: výška 26, okraj 10, mezera mezi ikonou a slovem 5. */
const badgeShape = { height: 26, paddingHorizontal: 10, gap: 5 } as const;

/**
 * Odznak stavu (návrh „Stavy a odznaky“): slovo na barevném podkladu z registru
 * `badgeKinds`. Slovo je vždy vidět; s velkým písmem odznak roste, nic se nezkracuje.
 */
export function Badge({ kind }: Props) {
  const { label, look } = badgeKinds[kind];

  return (
    <View style={[styles.badge, { backgroundColor: look.background }]}>
      {/* TODO(#423): ikona odznaku podle návrhu. */}
      <Text style={[styles.label, { color: look.foreground }]}>{label}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  badge: {
    alignSelf: 'flex-start',
    flexDirection: 'row',
    alignItems: 'center',
    minHeight: badgeShape.height,
    paddingHorizontal: badgeShape.paddingHorizontal,
    gap: badgeShape.gap,
    borderRadius: radii.pill,
  },
  label: typography.caption,
});
