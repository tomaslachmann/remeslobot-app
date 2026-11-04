import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { barSizes, colors, radii, spacing, typography } from '../../theme';

/**
 * Výřez obrazovky 300 vysoký jako karta v návrhu „Hlas · nahrávání“: lišta dole, nad ní
 * kus rozhovoru (bubliny nad lištou s mezerou 14), popisek stavu nad kartou. Jen pro příběhy.
 */
export function VoiceCard({ caption, children }: { caption: string; children: ReactNode }) {
  return (
    <View style={styles.column}>
      <Text style={styles.caption}>{caption}</Text>
      <View style={styles.card}>{children}</View>
    </View>
  );
}

const styles = StyleSheet.create({
  column: { gap: spacing.sm },
  caption: { ...typography.caption, textTransform: 'uppercase', letterSpacing: 0.66, color: colors.text.gray },
  card: {
    height: barSizes.glow.height,
    borderRadius: radii.sheet,
    borderWidth: 1,
    borderColor: colors.line.divider,
    overflow: 'hidden',
    justifyContent: 'flex-end',
    gap: spacing.ml,
    paddingHorizontal: spacing.ml,
    paddingBottom: barSizes.glow.below,
  },
});
