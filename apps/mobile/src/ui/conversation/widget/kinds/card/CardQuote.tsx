import { StyleSheet, View } from 'react-native';
import { colors } from '@/ui/theme';
import { CardHeader } from './CardHeader';
import { CardText } from './CardText';
import type { CardContent } from './cardContent';

/**
 * Citát v kartě: čí slova to jsou a ta slova na vlastním podkladu, ať na první pohled nesplynou s textem
 * karty. Obal není prvek pro čtečku (`accessible`), ta by jinak přečetla jen jeho a ne `spoken` uvnitř.
 */
export function CardQuote({ header, text }: NonNullable<CardContent['quote']>) {
  return (
    <View style={styles.quote}>
      {header ? <CardHeader {...header} /> : null}
      {text ? <CardText {...text} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  quote: { backgroundColor: colors.fill.surfaceSoft },
});
