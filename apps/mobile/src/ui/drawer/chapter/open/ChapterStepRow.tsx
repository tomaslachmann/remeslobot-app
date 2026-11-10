import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { colors, drawerSizes, spacing, textColorStyle, touchTarget, typography } from '@/ui/theme';
import { stepStates, type ChapterStep } from './stepStates';

/**
 * Jeden krok kapitoly: ikona stavu, krok a vpravo datum nebo důvod. Čtečka ho čte jako celek.
 * Má-li krok `onPress`, je to tlačítko s cílem na palec i v rukavicích; bez něj se jen čte.
 */
export function ChapterStepRow({ state, label, note, onPress }: ChapterStep) {
  const look = stepStates[state];
  const content = (
    <>
      <Icon name={look.icon} size={drawerSizes.stepIconSize} tint={look.tint} />
      <Text style={[styles.label, textColorStyle(look.tint)]}>{label}</Text>
      <Text style={styles.note}>{note}</Text>
    </>
  );
  const spoken = look.spoken({ label, note });

  return onPress === undefined ? (
    <View accessible accessibilityLabel={spoken} style={styles.step}>
      {content}
    </View>
  ) : (
    <Pressable accessible accessibilityRole="button" accessibilityLabel={spoken} onPress={onPress} style={[styles.step, styles.pressable]}>
      {content}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  step: { flexDirection: 'row', alignItems: 'center', gap: spacing.m },
  pressable: { minHeight: touchTarget },
  label: { ...typography.remark, flex: 1 },
  note: { ...typography.footnote, color: colors.text.gray },
});
