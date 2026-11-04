import { Pressable, ScrollView, StyleSheet, Text } from 'react-native';
import { controlSizes, radii, spacing, textColorStyle } from '../../theme';
import { touchSlop } from '../button/buttonShapes';
import { choiceAccessibilityState } from '../choice/choiceLooks';
import { frameStyle } from '../frame/frameStyle';
import type { SegmentOption } from '../segment/Segment';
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
 * nevejde, posouvá se do strany. Pro čtečku je to skupina přepínačů jako segment.
 */
export function FilterPills<Value extends string>({ label, options, value, onChange }: Props<Value>) {
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} accessibilityRole="radiogroup" accessibilityLabel={label} contentContainerStyle={styles.row}>
      {options.map((option) => {
        const selected = option.value === value;
        const look = selected ? filterLooks.selected : filterLooks.unselected;

        return (
          <Pressable
            key={option.value}
            accessibilityRole="radio"
            accessibilityLabel={option.label}
            accessibilityState={choiceAccessibilityState(selected, false)}
            hitSlop={touchSlop(pill.height)}
            onPress={() => onChange(option.value)}
            style={[styles.pill, frameStyle(look, { horizontal: pill.paddingHorizontal })]}
          >
            <Text style={[styles.label, textColorStyle(look.label)]}>{option.label}</Text>
          </Pressable>
        );
      })}
    </ScrollView>
  );
}

const pill = controlSizes.S;

const styles = StyleSheet.create({
  row: { gap: spacing.s },
  pill: { minHeight: pill.height, borderRadius: radii.pill, alignItems: 'center', justifyContent: 'center' },
  label: pill.label,
});
