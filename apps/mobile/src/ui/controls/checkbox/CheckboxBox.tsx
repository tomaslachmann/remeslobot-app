import { StyleSheet, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { checkboxSizes, colors, radii } from '@/ui/theme';

/** Čtvereček zaškrtávátka 26 se zatržením, samotný vzhled bez textu a bez čtečky; řádek, který ho nese, řekne stav čtečce sám. */
export function CheckboxBox({ checked }: { checked: boolean }) {
  return <View style={[styles.box, checked && styles.checked]}>{checked ? <Icon name="check" size={checkboxSizes.iconSize} tint={colors.text.onInk} /> : null}</View>;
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
