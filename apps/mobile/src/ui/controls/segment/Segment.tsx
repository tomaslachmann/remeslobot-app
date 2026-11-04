import { Pressable, StyleSheet, Text, View } from 'react-native';
import { choiceSizes, radii, spacing, textColorStyle, typography } from '../../theme';
import { choiceAccessibilityState, choiceLook } from '../choice/choiceLooks';
import { frameStyle } from '../frame/frameStyle';

export type SegmentOption<Value extends string> = { readonly value: Value; readonly label: string };

type Props<Value extends string> = {
  /** Co se volí („Jak chceš s Bárou mluvit“); čtečka to přečte u skupiny. */
  label: string;
  options: readonly SegmentOption<Value>[];
  value: Value;
  onChange: (value: Value) => void;
};

/**
 * Segment: jedna ze dvou až tří voleb („Hlasem / Textem“, návrh „Výběr“). Volby se dělí
 * o šířku rovným dílem. Pro čtečku je to skupina přepínačů.
 */
export function Segment<Value extends string>({ label, options, value, onChange }: Props<Value>) {
  return (
    <View accessibilityRole="radiogroup" accessibilityLabel={label} style={styles.group}>
      {options.map((option) => {
        const selected = option.value === value;
        const look = choiceLook(selected);

        return (
          <Pressable
            key={option.value}
            accessibilityRole="radio"
            accessibilityLabel={option.label}
            accessibilityState={choiceAccessibilityState(selected, false)}
            onPress={() => onChange(option.value)}
            style={[styles.option, frameStyle(look, segmentPadding)]}
          >
            <Text style={[styles.label, textColorStyle(look.label)]}>{option.label}</Text>
          </Pressable>
        );
      })}
    </View>
  );
}

/** Odsazení textu od okraje volby; okraj nezapnuté volby v něm započte `frameStyle`. */
const segmentPadding = { horizontal: spacing.m };

const styles = StyleSheet.create({
  group: { flexDirection: 'row', gap: spacing.s },
  option: {
    flex: 1,
    minHeight: choiceSizes.segmentHeight,
    borderRadius: radii.pill,
    alignItems: 'center',
    justifyContent: 'center',
  },
  label: { ...typography.choice, textAlign: 'center' },
});
