import { StyleSheet } from 'react-native';
import { colors } from '@/ui/theme';
import { StepLogFrame } from '@/ui/drawer/stepLog/frame/StepLogFrame';

export type DiscardedStepProps = {
  /** Čas kroku („7:20“). */
  time: string;
  /** Co Bára chystala a nakonec neudělala („Návrh slevy pro Dvořáka“). */
  step: string;
  /** Proč ho zahodila („nesedí s pravidly“). */
  reason: string;
  /** Odkaz zpět do rozhovoru, kde krok vznikl. */
  onOpen: () => void;
};

/**
 * Krok, který Bára zahodila (obrazovka 11h): přeškrtnutý Šedou, ikona koše a slovo
 * „zahodila“ před důvodem, ať to neříká jen přeškrtnutí (8b, pravidlo 3).
 */
export function DiscardedStep({ time, step, reason, onOpen }: DiscardedStepProps) {
  return (
    <StepLogFrame
      time={time}
      step={step}
      origin={`zahodila, ${reason}`}
      icon="trash"
      tint={colors.text.gray}
      stepStyle={styles.step}
      onOpen={onOpen}
    />
  );
}

const styles = StyleSheet.create({ step: { color: colors.text.gray, textDecorationLine: 'line-through' } });
