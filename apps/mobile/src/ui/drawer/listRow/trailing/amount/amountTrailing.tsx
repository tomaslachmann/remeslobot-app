import { StyleSheet, Text, View } from 'react-native';
import { Badge } from '@/ui/status/badge/Badge';
import { badgeKinds, type BadgeKindName } from '@/ui/status/badge/badgeKinds';
import { colors, spacing, typography } from '@/ui/theme';
import type { TrailingKind } from '@/ui/drawer/listRow/trailing/trailingKind';

/** Částka vpravo a pod ní stav slovem (doklad „2 375“ · „Po splatnosti“). */
export const amountTrailing: TrailingKind<{ readonly amount: string; readonly badge: BadgeKindName }> = {
  render: ({ amount, badge }) => (
    <View style={styles.stack}>
      <Text style={styles.amount}>{amount}</Text>
      <Badge kind={badge} />
    </View>
  ),
  spoken: ({ amount, badge }) => `${amount}, ${badgeKinds[badge].label}`,
};

const styles = StyleSheet.create({
  stack: { alignItems: 'flex-end', gap: spacing.xxs },
  amount: { ...typography.calloutStrong, color: colors.text.ink },
});
