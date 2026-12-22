import { StyleSheet, Text } from 'react-native';
import { useAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { colors, textColorStyle, typography } from '@/ui/theme';
import { PriceItemFrame } from '@/ui/drawer/priceList/item/frame/PriceItemFrame';

export type MissingPriceItemProps = {
  /** Název položky ceníku („Vyrovnání podkladu“). */
  name: string;
  /** Proč cena chybí („na fotce nečitelné“). */
  detail: string;
};

/** Co řemeslník udělá s chybějící cenou; slovo nese stav, tón Pozor ho jen podtrhne (8b, pravidlo 3). */
const askOf = ({ forms }: Assistant) => `řekni ${forms.dative}`;

/** Položka bez ceny (obrazovka 11f): celý řádek v tónu Pozor a místo ceny „řekni Báře“. */
export function MissingPriceItem({ name, detail }: MissingPriceItemProps) {
  const ask = askOf(useAssistant());

  return (
    <PriceItemFrame
      name={name}
      detail={detail}
      spoken={ask}
      trailing={<Text style={styles.ask}>{ask}</Text>}
      rowStyle={styles.row}
      detailStyle={styles.detail}
    />
  );
}

const attention = colors.status.attention;

const styles = StyleSheet.create({
  row: { backgroundColor: attention.background },
  detail: textColorStyle(attention.foreground),
  ask: { ...typography.controlSmall, ...textColorStyle(attention.foreground) },
});
