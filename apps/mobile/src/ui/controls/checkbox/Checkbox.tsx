import { StyleSheet, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { checkboxSizes, colors, radii } from '@/ui/theme';
import { ToggleRow } from '@/ui/controls/toggleRow/ToggleRow';

type Props = { label: string; checked: boolean; disabled?: boolean; onToggle: () => void };

/** Zaškrtávátko 26 se souhlasem přes celou šířku řádku (návrh „Zaškrtávátko · přepínač“). */
export function Checkbox({ label, checked, disabled = false, onToggle }: Props) {
  return (
    <ToggleRow
      role="checkbox"
      label={label}
      checked={checked}
      disabled={disabled}
      onToggle={onToggle}
      leading={
        <View style={[styles.box, checked && styles.checked]}>
          {checked ? <Icon name="check" size={checkboxSizes.iconSize} tint={colors.text.onInk} /> : null}
        </View>
      }
    />
  );
}

const styles = StyleSheet.create({
  box: {
    width: checkboxSizes.box,
    height: checkboxSizes.box,
    borderRadius: radii.checkbox,
    borderWidth: checkboxSizes.borderWidth,
    borderColor: colors.line.checkbox,
    alignItems: 'center',
    justifyContent: 'center',
  },
  checked: { backgroundColor: colors.fill.ink, borderColor: colors.fill.ink },
});
