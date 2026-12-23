import { StyleSheet, Text, View } from 'react-native';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { colors, sheetSizes, spacing, typography } from '@/ui/theme';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = { title: string; onClose: () => void; titleInContent: boolean };

/**
 * Nadpis listu (30): velký text, který čtečka ohlásí jako nadpis. Jednou ho kreslí `SheetHeader` vedle zavření,
 * při velkém písmu `SheetSurface` jako první věc posuvného obsahu.
 */
export function SheetTitle({ title }: { title: string }) {
  return (
    <Text accessibilityRole="header" maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.title}>
      {title}
    </Text>
  );
}

/**
 * Hlavička spodního listu (návrh „Spodní list · hlavička“): úchyt, nadpis 30 a zavření.
 * Úchyt je jen ozdoba (list se zavírá viditelným tlačítkem), čtečka ho přeskočí. Při velkém písmu (`titleInContent`)
 * zůstane na místě jen úchyt a zavření vpravo, nadpis se posouvá s obsahem: pevný nadpis o několika řádcích by
 * zabral polovinu výšky listu a zavření by sdílelo řádek s nadpisem.
 */
export function SheetHeader({ title, onClose, titleInContent }: Props) {
  return (
    <View style={styles.header}>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.handle} />
      <View style={styles.row}>
        {titleInContent ? null : <SheetTitle title={title} />}
        <View style={titleInContent ? styles.closeAlone : undefined}>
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
  closeAlone: { flex: 1, alignItems: 'flex-end' },
  title: { ...typography.title, flexShrink: 1, color: colors.text.ink },
});
