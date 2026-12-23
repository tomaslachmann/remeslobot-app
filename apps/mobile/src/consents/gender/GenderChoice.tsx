import { StyleSheet, Text, View } from 'react-native';
import { Segment, type SegmentOption } from '@/ui/controls/segment/Segment';
import { colors, spacing, typography } from '@/ui/theme';
import type { RegistrationGender } from '../RegistrationTexts';

/** Texty volby rodu v registraci; hodnoty jsou z kontraktu (`AccountGender`). */
export const genderChoiceTexts = {
  label: 'Pan, nebo paní?',
  hint: 'Podle toho o tobě budeme mluvit se zákazníky, třeba „zeptám se pana Hájka“.',
  options: [
    { value: 'male', label: 'Pan' },
    { value: 'female', label: 'Paní' },
  ] satisfies readonly SegmentOption<RegistrationGender>[],
} as const;

type Props = { value: RegistrationGender | null; onChange: (gender: RegistrationGender) => void };

/**
 * Rod nového uživatele v registraci (#1062, zakladatel 14. 11.: „Rod povinný v registraci“):
 * jedna ze dvou voleb, na začátku nevybraná. Rod se neodvozuje ze jména, řekne ho člověk.
 */
export function GenderChoice({ value, onChange }: Props) {
  return (
    <View style={styles.choice}>
      {/* Otázku čtečka přečte jako popisek skupiny; viditelný nadpis by ji řekl podruhé. */}
      <Text accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.label}>
        {genderChoiceTexts.label}
      </Text>
      <Segment label={genderChoiceTexts.label} options={genderChoiceTexts.options} value={value} onChange={onChange} />
      <Text style={styles.hint}>{genderChoiceTexts.hint}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  choice: { gap: spacing.s },
  label: { ...typography.calloutStrong, color: colors.text.ink },
  hint: { ...typography.callout, color: colors.text.gray },
});
