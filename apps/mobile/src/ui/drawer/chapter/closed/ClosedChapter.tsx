import { StyleSheet, Text, View } from 'react-native';
import { Badge } from '../../../status/badge/Badge';
import { badgeKinds, type BadgeKindName } from '../../../status/badge/badgeKinds';
import { colors, radii, spacing, typography } from '../../../theme';

export type ClosedChapterProps = {
  /** Název zakázky („Koupelna 2024“). */
  title: string;
  /** Co se dělalo a za kolik, jednou řádkou („obklad · 22 300 Kč“). */
  summary: string;
  /** Jak zakázka skončila slovem („Zaplaceno“). */
  badge: BadgeKindName;
};

/**
 * Uzavřená kapitola sbalená na jeden řádek se stavem (návrh „Kapitola (zakázka)“). Čtečka ji
 * čte jako celek: název, shrnutí a stav.
 */
export function ClosedChapter({ title, summary, badge }: ClosedChapterProps) {
  return (
    <View accessible accessibilityLabel={`${title}, ${summary}, ${badgeKinds[badge].label}`} style={styles.row}>
      <View style={styles.texts}>
        <Text style={styles.title}>{title}</Text>
        <Text style={styles.summary}>{summary}</Text>
      </View>
      <Badge kind={badge} />
    </View>
  );
}

const styles = StyleSheet.create({
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: spacing.m,
    paddingVertical: spacing.ml,
    paddingHorizontal: spacing.l,
    borderWidth: 1,
    borderColor: colors.line.divider,
    borderRadius: radii.panel,
  },
  texts: { flex: 1 },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  summary: { ...typography.footnote, color: colors.text.gray },
});
