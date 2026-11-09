import { useState } from 'react';
import { Animated, Pressable, StyleSheet, Text } from 'react-native';
import { heardSentence } from '@/ui/conversation/assistantSentence/markup/sentenceMarkup';
import { Icon } from '@/ui/icon/Icon';
import { colors, minimumTouchTarget, motion, spacing, textColorStyle, typography } from '@/ui/theme';
import { useFadeIn } from './useFadeIn';

const CARET = 12;

type Props = {
  /** „Přemýšlela 6 s“. */
  label: string;
  /** Co ťuknutí udělá, pro čtečku. */
  showHint: string;
  thought: string;
  /** Doběhlo právě teď: řádek se ukáže plynule. Záznam ze seznamu stojí v klidu. */
  arriving: boolean;
};

/**
 * Sbalené přemýšlení nad odpovědí (návrh 35b); ťuknutím se ukáže celé (35c). Čtečka přečte přepínač
 * s popisem stavu a po rozbalení samostatně text, ve stejném pořadí jako oko.
 */
export function ThinkingTrace({ label, showHint, thought, arriving }: Props) {
  const [open, setOpen] = useState(false);
  const arrival = useFadeIn(arriving, motion.thinking.traceFadeIn, spacing.ml);
  const tint = open ? colors.text.ink : colors.text.gray;

  return (
    <Animated.View style={arrival}>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={label}
        accessibilityHint={open ? undefined : showHint}
        accessibilityState={{ expanded: open }}
        onPress={() => setOpen(!open)}
        style={styles.toggle}
      >
        <Icon name={open ? 'caretDown' : 'chevron'} size={CARET} tint={tint} />
        <Text style={[open ? styles.labelOpen : styles.label, textColorStyle(tint)]}>{label}</Text>
      </Pressable>
      {open ? <Text style={styles.thought}>{heardSentence(thought)}</Text> : null}
    </Animated.View>
  );
}

const styles = StyleSheet.create({
  toggle: { flexDirection: 'row', alignItems: 'center', alignSelf: 'flex-start', gap: spacing.s, minHeight: minimumTouchTarget },
  label: typography.footnote,
  labelOpen: { ...typography.footnote, fontWeight: typography.controlSmall.fontWeight },
  thought: {
    ...typography.callout,
    ...textColorStyle(colors.text.gray),
    paddingLeft: spacing.ml,
    borderLeftWidth: spacing.xxxs,
    borderLeftColor: colors.line.bubble,
  },
});
