import type { ReactNode } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { colors, spacing, typography } from '@/ui/theme';

/** Stránka příběhu ovládání: sekce pod sebou, posouvá se při velkém písmu. */
export function StoryPage({ children }: { children: ReactNode }) {
  return <ScrollView contentContainerStyle={styles.page}>{children}</ScrollView>;
}

/**
 * Sekce s popiskem jako v návrhu („Primary · default / hover / disabled“). Prvky stojí vedle
 * sebe a zalomí se (`row`), nebo pod sebou přes celou šířku (`column`, pole a akce obrazovky).
 */
export function StorySection({ title, layout = 'row', children }: { title: string; layout?: keyof typeof layouts; children: ReactNode }) {
  return (
    <View style={styles.section}>
      <Text style={styles.caption}>{title}</Text>
      <View style={layouts[layout]}>{children}</View>
    </View>
  );
}

const layouts = StyleSheet.create({
  row: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: spacing.sm },
  column: { gap: spacing.sm },
});

const styles = StyleSheet.create({
  page: { gap: spacing.xxl, paddingBottom: spacing.xxl },
  section: { gap: spacing.s },
  caption: { ...typography.caption, textTransform: 'uppercase', letterSpacing: 0.66, color: colors.text.gray },
});
