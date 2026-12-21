import { StyleSheet, Text, View } from 'react-native';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { colors, sheetSizes, spacing, typography } from '@/ui/theme';

type Props = { title: string; onClose: () => void };

/**
 * Hlavička spodního listu (návrh „Spodní list · hlavička“): úchyt, nadpis 30 a zavření.
 * Úchyt je jen ozdoba (list se zavírá viditelným tlačítkem), čtečka ho přeskočí. Při velkém písmu je zavření nad nadpisem
 * vpravo a nadpis má celou šířku: vedle tlačítka by se jméno lámalo uprostřed slova a zabralo třetinu obrazovky.
 */
export function SheetHeader({ title, onClose }: Props) {
  const stacked = useLargeText();

  return (
    <View style={styles.header}>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.handle} />
      <View style={[styles.row, stacked && styles.rowStacked]}>
        <Text accessibilityRole="header" numberOfLines={stacked ? 3 : undefined} style={styles.title}>
          {title}
        </Text>
        <View style={stacked && styles.closeStacked}>
          <IconButton kind="close" onPress={onClose} />
        </View>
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
  rowStacked: { flexDirection: 'column-reverse', alignItems: 'stretch' },
  closeStacked: { alignSelf: 'flex-end' },
  title: { ...typography.title, flexShrink: 1, color: colors.text.ink },
});
