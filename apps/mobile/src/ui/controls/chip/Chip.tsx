import { Pressable, StyleSheet, Text } from 'react-native';
import { Icon } from '../../icon/Icon';
import type { IconName } from '../../icon/icons';
import { choiceSizes, opacity, radii, spacing, textColorStyle, typography } from '../../theme';
import { choiceAccessibilityState, choiceFrameStyle, choiceLook } from '../choice/choiceLooks';

type Props = { label: string; selected: boolean; onToggle: () => void; icon?: IconName; disabled?: boolean };

/**
 * Čip: jedna z víc voleb, které jdou zapnout najednou (návrh „Výběr“). Zapnutý má fajfku
 * místo své ikony. Pro čtečku je to zaškrtávátko.
 */
export function Chip({ label, selected, onToggle, icon, disabled = false }: Props) {
  const look = choiceLook(selected);
  const glyph = selected ? 'check' : icon;

  return (
    <Pressable
      accessibilityRole="checkbox"
      accessibilityLabel={label}
      accessibilityState={choiceAccessibilityState(selected, disabled)}
      disabled={disabled}
      onPress={onToggle}
      style={[styles.chip, choiceFrameStyle(look), disabled && styles.disabled]}
    >
      {glyph ? <Icon name={glyph} size={choiceSizes.chipIconSize} tint={look.label} /> : null}
      <Text style={[styles.label, textColorStyle(look.label)]}>{label}</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  chip: {
    minHeight: choiceSizes.chipHeight,
    paddingStart: choiceSizes.chipPaddingStart,
    paddingEnd: choiceSizes.chipPaddingEnd,
    borderRadius: radii.pill,
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'flex-start',
    gap: spacing.s,
  },
  label: { ...typography.choice, flexShrink: 1 },
  disabled: { opacity: opacity.disabled },
});
