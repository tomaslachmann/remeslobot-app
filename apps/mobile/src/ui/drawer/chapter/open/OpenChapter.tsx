import { StyleSheet, Text, View } from 'react-native';
import { Badge } from '@/ui/status/badge/Badge';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';
import { colors, spacing, typography } from '@/ui/theme';
import { ChapterSteps } from './ChapterSteps';
import type { ChapterStep } from './stepStates';

export type OpenChapterProps = {
  /** Název zakázky („Podlaha 2026“). */
  title: string;
  /** Stav zakázky slovem („Rozdělaná“). */
  badge: BadgeKindName;
  /** Co je dobré vědět hned pod názvem, jednou řádkou (peníze zakázky). */
  note?: string | undefined;
  /** Kroky od nejstaršího: hotové s datem, čekající s důvodem. */
  steps: readonly ChapterStep[];
};

/**
 * Otevřená kapitola (návrh „Kapitola (zakázka)“): karta s názvem, stavem a průběhem po
 * krocích. Název je pro čtečku nadpis, každý krok čte jako celek.
 */
export function OpenChapter({ title, badge, note, steps }: OpenChapterProps) {
  return (
    <ChapterSteps steps={steps}>
      <View style={styles.header}>
        <Text accessibilityRole="header" style={styles.title}>
          {title}
        </Text>
        <Badge kind={badge} />
      </View>
      {note === undefined ? null : <Text style={styles.note}>{note}</Text>}
    </ChapterSteps>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: spacing.s },
  title: { ...typography.cardTitle, flexShrink: 1, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
