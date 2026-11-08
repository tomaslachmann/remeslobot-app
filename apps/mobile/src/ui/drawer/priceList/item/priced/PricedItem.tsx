import { StyleSheet, Text } from 'react-native';
import { colors, typography } from '@/ui/theme';
import { PriceItemFrame } from '@/ui/drawer/priceList/item/frame/PriceItemFrame';

export type PricedItemProps = {
  /** Název položky ceníku („Pokládka vinylu“). */
  name: string;
  /** Kolikrát a kdy se použila („použito 14× · naposledy dnes“). */
  detail: string;
  /** Cena, jak ji ukázat („350“); formát i výpočet jsou u volajícího. */
  price: string;
  /** Jednotka hned za cenou („Kč/m²“). */
  unit: string;
};

/** Položka s cenou (obrazovka 11f): cena s jednotkou vpravo, podtržená. */
export function PricedItem({ name, detail, price, unit }: PricedItemProps) {
  const priceWithUnit = `${price} ${unit}`;

  return <PriceItemFrame name={name} detail={detail} spoken={priceWithUnit} trailing={<Text style={styles.price}>{priceWithUnit}</Text>} />;
}

const styles = StyleSheet.create({
  price: { ...typography.amount, color: colors.text.ink, textDecorationLine: 'underline', textDecorationColor: colors.line.priceUnderline },
});
