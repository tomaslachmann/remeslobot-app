import { ScrollView, StyleSheet } from 'react-native';
import { controlSizes, radii, spacing } from '@/ui/theme';
import { touchSlop } from '@/ui/controls/button/buttonShapes';
import { ChoiceRadio } from '@/ui/controls/choice/ChoiceRadio';
import type { SegmentOption } from '@/ui/controls/segment/Segment';
import { filterLooks } from './filterLooks';

type Props<Value extends string> = {
  /** Co se filtrem volí („Zúžit historii na zakázku“); čtečka to přečte u skupiny. */
  label: string;
  options: readonly SegmentOption<Value>[];
  value: Value;
  onChange: (value: Value) => void;
};

/**
 * Filtr: řada pilulek, z nichž platí právě jedna („Všechno · Podlaha 2026 · Koupelna 2024“
 * v místnosti, 17a). Pilulka má šířku podle textu a výšku S 36 s dotykem 44; když se řada
 * nevejde, posouvá se do strany. Volba je stejná jako v segmentu (`ChoiceRadio`), liší se
 * rozložení a vzhled vypnuté volby.
 */
export function FilterPills<Value extends string>({ label, options, value, onChange }: Props<Value>) {
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} accessibilityRole="radiogroup" accessibilityLabel={label} contentContainerStyle={styles.row}>
      {options.map((option) => (
        <ChoiceRadio
          key={option.value}
          label={option.label}
          selected={option.value === value}
          looks={filterLooks}
          padding={pillPadding}
          style={styles.pill}
          labelStyle={styles.label}
          hitSlop={touchSlop(pill.height)}
          onPress={() => onChange(option.value)}
        />
      ))}
    </ScrollView>
  );
}

const pill = controlSizes.S;
const pillPadding = { horizontal: pill.paddingHorizontal };

const styles = StyleSheet.create({
  row: { gap: spacing.s },
  pill: { minHeight: pill.height, borderRadius: radii.pill, alignItems: 'center', justifyContent: 'center' },
  label: pill.label,
});
