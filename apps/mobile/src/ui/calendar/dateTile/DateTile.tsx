import { StyleSheet, Text, View } from 'react-native';
import { drawerSizes, radii, spacing, textColorStyle, typography } from '../../theme';
import { dayLooks, type DayLookName } from './dayLooks';

/**
 * Pořadí v dlaždici: zkratka dne nad číslem (řádek dne, volné okno „PO 2“), nebo číslo nad
 * měsícem (návštěva „14 říj 26“, návrh 7f). Dlaždice se podle místa nevětví, bere pořadí odsud.
 */
const orders = { labelFirst: 'column', numberFirst: 'column-reverse' } as const;

type Props = {
  /** Dnešek tmavý, ostatní dny šedé. */
  when: DayLookName;
  /** Malý popisek: zkratka dne („ČT“), nebo měsíc a rok („říj 26“). */
  label: string;
  /** Den v měsíci („29“). */
  number: string;
  order?: keyof typeof orders;
};

/**
 * Dlaždice s datem (návrh „Řádek dne“, 7f): popisek a velké číslo dne na podkladu dne. Čtečka
 * ji nečte, datum slovy řekne řádek, ve kterém dlaždice stojí.
 */
export function DateTile({ when, label, number, order = 'labelFirst' }: Props) {
  const look = dayLooks[when];

  return (
    <View
      accessibilityElementsHidden
      importantForAccessibility="no-hide-descendants"
      style={[styles.tile, { backgroundColor: look.background, flexDirection: orders[order] }]}
    >
      <Text style={[styles.label, textColorStyle(look.dayName)]}>{label}</Text>
      <Text style={[styles.number, textColorStyle(look.dayNumber)]}>{number}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  tile: {
    minWidth: drawerSizes.dayTile.width,
    minHeight: drawerSizes.dayTile.height,
    paddingHorizontal: spacing.xxs,
    borderRadius: radii.tile,
    alignItems: 'center',
    justifyContent: 'center',
  },
  label: typography.dayName,
  number: typography.dayNumber,
});
