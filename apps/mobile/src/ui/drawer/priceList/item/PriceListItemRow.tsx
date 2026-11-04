import { StyleSheet, Text, View } from 'react-native';
import { colors, drawerSizes, spacing, typography } from '../../../theme';

type Props = {
  /** Název položky ceníku („Pokládka vinylu“). */
  name: string;
  /** Jednotka ceny („Kč / m²“). */
  unit: string;
  /** Cena, jak ji ukázat („350“); formát i výpočet jsou u volajícího. */
  price: string;
};

/**
 * Položka ceníku (návrh „Ceník a pravidlo“, `CONTEXT.md` Položka ceníku): název, jednotka
 * a cena vpravo. Mění se hlasem, ne tady, proto řádek nic neovládá. Čtečka přečte název,
 * cenu a jednotku jako jeden celek.
 */
export function PriceListItemRow({ name, unit, price }: Props) {
  return (
    <View accessible accessibilityLabel={`${name}, ${price} ${unit}`} style={styles.row}>
      <Text style={styles.name}>{name}</Text>
      <Text style={styles.unit}>{unit}</Text>
      <Text style={styles.price}>{price}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'baseline', gap: spacing.s, paddingVertical: spacing.m, paddingHorizontal: spacing.l },
  name: { ...typography.calloutStrong, flex: 1, color: colors.text.ink },
  unit: { ...typography.footnote, color: colors.text.gray },
  price: { ...typography.amount, minWidth: drawerSizes.priceMinWidth, textAlign: 'right', color: colors.text.ink },
});
