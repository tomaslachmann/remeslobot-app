import type { ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { colors, radii, shadows, spacing } from '@/ui/theme';
import { ChapterStepRow } from './ChapterStepRow';
import type { ChapterStep } from './stepStates';

type Props = {
  /** Kroky od nejstaršího: hotové s datem, čekající s důvodem. */
  steps: readonly ChapterStep[];
  /** Co karta nese nad kroky (název a stav otevřené kapitoly); detail zakázky nad kroky nic nemá. */
  children?: ReactNode;
};

/** Karta s průběhem po krocích (návrh „Kapitola (zakázka)“, 25b); každý krok čtečka čte jako celek. */
export function ChapterSteps({ steps, children }: Props) {
  return (
    <View style={styles.card}>
      {children}
      {steps.map((step, index) => (
        <ChapterStepRow key={index} {...step} />
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  card: {
    padding: spacing.l,
    gap: spacing.m,
    borderWidth: 1,
    borderColor: colors.line.divider,
    borderRadius: radii.card,
    backgroundColor: colors.fill.paper,
    boxShadow: [shadows.card],
  },
});
