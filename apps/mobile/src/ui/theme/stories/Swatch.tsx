import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { colors, radii, spacing, typography } from '..';

type Props = { name: string; color: string; note?: string; children?: ReactNode };

/** Vzorek barvy s názvem a hodnotou (příběh tokenů). */
export function Swatch({ name, color, note, children }: Props) {
  return (
    <View style={styles.row}>
      <View style={[styles.chip, { backgroundColor: color }]}>{children}</View>
      <View style={styles.text}>
        <Text style={styles.name}>{name}</Text>
        <Text style={styles.note}>{note ? `${color} · ${note}` : color}</Text>
      </View>
    </View>
  );
}

/** Nadpis skupiny tokenů. */
export function Group({ title, note, children }: { title: string; note: string; children: ReactNode }) {
  return (
    <View style={styles.group}>
      <Text accessibilityRole="header" style={styles.title}>
        {title}
      </Text>
      <Text style={styles.note}>{note}</Text>
      {children}
    </View>
  );
}

const styles = StyleSheet.create({
  group: { gap: spacing.m, paddingBottom: spacing.xxl },
  title: { ...typography.heading, color: colors.ink },
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.m },
  chip: {
    width: 44,
    height: 44,
    borderRadius: radii.tile,
    borderWidth: 1,
    borderColor: colors.line,
    alignItems: 'center',
    justifyContent: 'center',
  },
  text: { flex: 1 },
  name: { ...typography.calloutStrong, color: colors.ink },
  note: { ...typography.footnote, color: colors.gray },
});
