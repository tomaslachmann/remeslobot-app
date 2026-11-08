import { StyleSheet, Text, View } from 'react-native';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { colors, sheetSizes, spacing, typography } from '@/ui/theme';

type Props = { title: string; onClose: () => void };

/**
 * Hlavička spodního listu (návrh „Spodní list · hlavička“): úchyt, nadpis 30 a zavření.
 * Úchyt je jen ozdoba (list se zavírá viditelným tlačítkem), čtečka ho přeskočí.
 */
export function SheetHeader({ title, onClose }: Props) {
  return (
    <View style={styles.header}>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.handle} />
      <View style={styles.row}>
        <Text accessibilityRole="header" style={styles.title}>
          {title}
        </Text>
        <IconButton kind="close" onPress={onClose} />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  header: { gap: spacing.ml },
  handle: {
    alignSelf: 'center',
    width: sheetSizes.handleWidth,
    height: sheetSizes.handleHeight,
    borderRadius: sheetSizes.handleRadius,
    backgroundColor: colors.line.handle,
  },
  row: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: spacing.m },
  title: { ...typography.title, flexShrink: 1, color: colors.text.ink },
});
