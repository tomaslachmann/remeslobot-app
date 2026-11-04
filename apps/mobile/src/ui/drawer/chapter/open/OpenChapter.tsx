import { StyleSheet, Text, View } from 'react-native';
import { Badge } from '../../../status/badge/Badge';
import type { BadgeKindName } from '../../../status/badge/badgeKinds';
import { colors, radii, shadows, spacing, typography } from '../../../theme';
import { ChapterStepRow } from './ChapterStepRow';
import type { ChapterStep } from './stepStates';

export type OpenChapterProps = {
  /** Název zakázky („Podlaha 2026“). */
  title: string;
  /** Stav zakázky slovem („Rozdělaná“). */
  badge: BadgeKindName;
  /** Kroky od nejstaršího: hotové s datem, čekající s důvodem. */
  steps: readonly ChapterStep[];
};

/**
 * Otevřená kapitola (návrh „Kapitola (zakázka)“): karta s názvem, stavem a průběhem po
 * krocích. Název je pro čtečku nadpis, každý krok čte jako celek.
 */
export function OpenChapter({ title, badge, steps }: OpenChapterProps) {
  return (
    <View style={styles.card}>
      <View style={styles.header}>
        <Text accessibilityRole="header" style={styles.title}>
          {title}
        </Text>
        <Badge kind={badge} />
      </View>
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
  header: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: spacing.s },
  title: { ...typography.cardTitle, flexShrink: 1, color: colors.text.ink },
});
