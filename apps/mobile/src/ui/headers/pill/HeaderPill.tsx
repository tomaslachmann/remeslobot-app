import { Pressable, StyleSheet, Text } from 'react-native';
import { Icon } from '../../icon/Icon';
import { colors, headerPillSizes, radii, typography } from '../../theme';
import { headerPillKinds, type HeaderPillKindName } from './headerPillKinds';

/** Pilulka v hlavičce: druh a co se stane po ťuknutí. */
export type HeaderPillAction = {
  kind: HeaderPillKindName;
  /** Popisek na pilulce i pro čtečku („Šuplík“, „Zpět k Báře“); skládá ho volající. */
  label: string;
  onPress: () => void;
};

/**
 * Pilulka 44 v hlavičce s ikonou a popiskem (návrh „Vstup a hlavička“): Šuplík, nebo Zpět.
 * Je to navigace, ne jeden ze čtyř typů tlačítek, proto má vlastní registr druhů.
 */
export function HeaderPill({ kind, label, onPress }: HeaderPillAction) {
  const look = headerPillKinds[kind];

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      onPress={onPress}
      style={({ pressed }) => [styles.pill, { paddingStart: look.paddingStart, backgroundColor: pressed ? look.pressedBackground : look.background }]}
    >
      <Icon name={look.icon} size={look.iconSize} tint={colors.text.ink} />
      <Text style={styles.label}>{label}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  pill: {
    minHeight: headerPillSizes.height,
    paddingEnd: headerPillSizes.paddingEnd,
    borderRadius: radii.pill,
    flexDirection: 'row',
    alignItems: 'center',
    gap: headerPillSizes.gap,
  },
  label: { ...typography.choice, color: colors.text.ink },
});
