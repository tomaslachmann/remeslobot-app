import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, typography, widgetSizes } from '../../../../theme';
import type { CardContent } from './cardContent';

/** Patička karty se součtem: popisek vlevo šedě, velké číslo vpravo. */
export function CardTotal({ label, value }: NonNullable<CardContent['total']>) {
  return (
    <View accessible accessibilityLabel={`${label} ${value}`} style={styles.total}>
      <Text style={styles.label}>{label}</Text>
      <Text style={styles.value}>{value}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  total: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: spacing.m,
    paddingTop: spacing.m,
    paddingHorizontal: spacing.l,
    paddingBottom: spacing.l,
    borderTopWidth: widgetSizes.borderWidth,
    borderTopColor: colors.line.divider,
  },
  label: { ...typography.body, color: colors.text.gray },
  value: { ...typography.total, color: colors.text.ink },
});
