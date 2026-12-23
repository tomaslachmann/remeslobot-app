import { Pressable, StyleSheet, Text, View } from 'react-native';
import { colors, headerPillSizes, radii, typography } from '@/ui/theme';
import { headerPillKinds, type HeaderPillKindName } from './headerPillKinds';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

/** Pilulka v hlavičce: druh a co se stane po ťuknutí. */
export type HeaderPillAction = {
  kind: HeaderPillKindName;
  /** Co ťuknutí udělá, pro čtečku („Šuplík“, „Zpět k Báře“); skládá ho volající. */
  label: string;
  /** Text na pilulce, když se liší od popisku pro čtečku (pilulka „Bára“, čtečka „Zpět k Báře“). */
  title?: string;
  onPress: () => void;
};

/**
 * Pilulka 44 v hlavičce se značkou a textem (návrh „Vstup a hlavička“, 17a): Šuplík, Zpět,
 * nebo Bára v místnosti. Je to navigace, ne jeden ze čtyř typů tlačítek, proto má vlastní
 * registr druhů. Čtečka přečte jen popisek, značku přeskočí.
 */
export function HeaderPill({ kind, label, title = label, onPress }: HeaderPillAction) {
  const look = headerPillKinds[kind];

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      onPress={onPress}
      style={({ pressed }) => [
        styles.pill,
        { paddingStart: look.paddingStart, paddingEnd: look.paddingEnd, backgroundColor: pressed ? look.pressedBackground : look.background },
      ]}
    >
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        {look.mark}
      </View>
      <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.label}>{title}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  pill: {
    minHeight: headerPillSizes.height,
    flexShrink: 1,
    borderRadius: radii.pill,
    flexDirection: 'row',
    alignItems: 'center',
    gap: headerPillSizes.gap,
  },
  label: { ...typography.choice, flexShrink: 1, color: colors.text.ink },
});
