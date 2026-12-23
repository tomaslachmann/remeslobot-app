import { Text, type StyleProp, type TextStyle } from 'react-native';

/**
 * Částka jako nedělitelný celek: vždy na jednom řádku, a když se nevejde (velké písmo, úzká dlaždice),
 * zmenší se písmo. Nezlomitelné mezery samy nestačí, slovo delší než řádek systém zlomí uprostřed.
 */
export function AmountText({ children, style }: { children: string; style?: StyleProp<TextStyle> }) {
  return (
    <Text numberOfLines={1} adjustsFontSizeToFit style={style}>
      {children}
    </Text>
  );
}
