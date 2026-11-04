import { StyleSheet, Text, View } from 'react-native';
import { Icon } from '../../../icon/Icon';
import { colors, drawerSizes, spacing, textColorStyle, typography } from '../../../theme';
import { stepStates, type ChapterStep } from './stepStates';

/** Jeden krok kapitoly: ikona stavu, krok a vpravo datum nebo důvod. Čtečka ho čte jako celek. */
export function ChapterStepRow({ state, label, note }: ChapterStep) {
  const look = stepStates[state];

  return (
    <View accessible accessibilityLabel={look.spoken({ label, note })} style={styles.step}>
      <Icon name={look.icon} size={drawerSizes.stepIconSize} tint={look.tint} />
      <Text style={[styles.label, textColorStyle(look.tint)]}>{label}</Text>
      <Text style={styles.note}>{note}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  step: { flexDirection: 'row', alignItems: 'center', gap: spacing.m },
  label: { ...typography.subhead, flex: 1 },
  note: { ...typography.footnote, color: colors.text.gray },
});
