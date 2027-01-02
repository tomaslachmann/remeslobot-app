import { StyleSheet, View } from 'react-native';
import { choiceSizes, radii, spacing, typography } from '@/ui/theme';
import { ChoiceRadio } from '@/ui/controls/choice/ChoiceRadio';
import { choiceLooks } from '@/ui/controls/choice/choiceLooks';

export type SegmentOption<Value extends string> = { readonly value: Value; readonly label: string };

type Props<Value extends string> = {
  /** Co se volí („Jak chceš s Bárou mluvit“); čtečka to přečte u skupiny. */
  label: string;
  options: readonly SegmentOption<Value>[];
  /** `null`, dokud není vybráno nic (povinná volba bez výchozí hodnoty). */
  value: Value | null;
  onChange: (value: Value) => void;
  /** Volit teď nejde (běží odeslání, není signál). */
  disabled?: boolean;
};

/**
 * Segment: jedna ze dvou až tří voleb („Hlasem / Textem“, návrh „Výběr“). Volby se dělí
 * o šířku rovným dílem. Pro čtečku je to skupina přepínačů.
 */
export function Segment<Value extends string>({ label, options, value, onChange, disabled = false }: Props<Value>) {
  return (
    <View accessibilityRole="radiogroup" accessibilityLabel={label} style={styles.group}>
      {options.map((option) => (
        <ChoiceRadio
          key={option.value}
          label={option.label}
          selected={option.value === value}
          looks={choiceLooks}
          padding={segmentPadding}
          style={styles.option}
          labelStyle={styles.label}
          disabled={disabled}
          onPress={() => onChange(option.value)}
        />
      ))}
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
