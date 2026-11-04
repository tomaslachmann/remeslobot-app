import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, typography } from '../theme';

type Props = { title: string; children: ReactNode; wrap?: boolean };

/**
 * Oddíl příběhu jako v návrhu „Komponenty · náš bootstrap“: popisek verzálkami a pod ním
 * prvky v řadě s mezerou 10 (nebo pod sebou).
 */
export function StorySection({ title, children, wrap = true }: Props) {
  return (
    <View style={styles.section}>
      <Text style={styles.title}>{title.toUpperCase()}</Text>
      <View style={wrap ? styles.row : styles.column}>{children}</View>
    </View>
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.s },
  title: { ...typography.caption, color: colors.text.gray, letterSpacing: 0.66 },
  row: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: spacing.sm },
  column: { gap: spacing.s },
});
