import { Animated, StyleSheet, Text, View } from 'react-native';
import { heardSentence } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { ThinkingOrb } from '@/ui/identity/orb/thinking/ThinkingOrb';
import { colors, motion, spacing, textColorStyle, typography } from '@/ui/theme';
import { ThoughtLine } from './ThoughtLine';
import type { ThoughtWord } from './thoughtWords';
import { useFadeIn } from './useFadeIn';

type Props = {
  label: string;
  /** Text přemýšlení, jak ho přečte čtečka; prázdný = zatím jen koule. */
  thought: string;
  words: readonly ThoughtWord[];
};

/**
 * Bára přemýšlí (návrh 35a): koule, popisek a pod nimi jeden řádek šedého textu. Řádek se ukazuje
 * i prázdný, ať text přijde bez poskočení. Čtečka jednou ohlásí, že Bára přemýšlí, a na řádku přečte
 * jeden prvek s celým textem, ne po slovech.
 */
export function ThinkingStage({ label, thought, words }: Props) {
  const arrival = useFadeIn(true, motion.thinking.fadeIn, spacing.ml);
  const heard = heardSentence(thought);
  useAnnouncement(label);

  return (
    <Animated.View accessible accessibilityLabel={heard === '' ? label : `${label}: ${heard}`} style={[styles.stage, arrival]}>
      <View style={styles.presence} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <ThinkingOrb />
        <Text style={styles.label}>{label}</Text>
      </View>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <ThoughtLine words={words} />
      </View>
    </Animated.View>
  );
}

const styles = StyleSheet.create({
  stage: { gap: spacing.ml },
  presence: { flexDirection: 'row', alignItems: 'center', gap: spacing.ml, paddingLeft: spacing.xxs },
  label: { ...typography.choice, ...textColorStyle(colors.text.inkSoft) },
});
