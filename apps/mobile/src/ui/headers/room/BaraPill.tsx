import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Orb } from '../../identity/orb/Orb';
import { colors, radii, roomHeaderSizes, typography } from '../../theme';

type Props = {
  /** Co ťuknutí udělá, pro čtečku („Zpět k Báře“). */
  label: string;
  onPress: () => void;
};

/**
 * Pilulka Báry v hlavičce místnosti (17a): koule 32 a jméno na papíru 90 %. Ťuknutí vrátí
 * do rozhovoru s Bárou; čtečka přečte, kam se vracíš, kouli přeskočí.
 */
export function BaraPill({ label, onPress }: Props) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      onPress={onPress}
      style={({ pressed }) => [styles.pill, { backgroundColor: pressed ? colors.fill.paper : colors.fill.paperOnGlow }]}
    >
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <Orb size="pill" />
      </View>
      <Text style={styles.name}>Bára</Text>
    </Pressable>
  );
}

const pill = roomHeaderSizes.pill;

const styles = StyleSheet.create({
  pill: {
    minHeight: pill.height,
    paddingStart: pill.paddingStart,
    paddingEnd: pill.paddingEnd,
    gap: pill.gap,
    borderRadius: radii.pill,
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'flex-start',
  },
  name: { ...typography.choice, color: colors.text.ink },
});
