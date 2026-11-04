import type { ReactNode } from 'react';
import { StyleSheet, Text, View, type StyleProp, type TextStyle, type ViewStyle } from 'react-native';
import { colors, spacing, typography } from '../../../../theme';

type Props = {
  name: string;
  /** Druhý řádek („použito 14× · naposledy dnes“, „na fotce nečitelné“). */
  detail: string;
  /** Co čtečka přečte za názvem a podrobností (to, co je vpravo). */
  spoken: string;
  /** Vpravo: cena s jednotkou, nebo co s chybějící cenou udělat. */
  trailing: ReactNode;
  /** Vzhled řádku a podrobnosti podle podoby (bez ceny je v tónu Pozor). */
  rowStyle?: StyleProp<ViewStyle>;
  detailStyle?: StyleProp<TextStyle>;
};

/**
 * Společný rám položky ceníku (obrazovka 11f): název, pod ním podrobnost a vpravo cena.
 * Mění se hlasem, ne tady, proto řádek nic neovládá. Čtečka přečte položku jako jeden celek.
 */
export function PriceItemFrame({ name, detail, spoken, trailing, rowStyle, detailStyle }: Props) {
  return (
    <View accessible accessibilityLabel={`${name}, ${detail}, ${spoken}`} style={[styles.row, rowStyle]}>
      <View style={styles.texts}>
        <Text style={styles.name}>{name}</Text>
        <Text style={[styles.detail, detailStyle]}>{detail}</Text>
      </View>
      {trailing}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingVertical: spacing.ml, paddingHorizontal: spacing.l },
  texts: { flex: 1 },
  name: { ...typography.calloutStrong, color: colors.text.ink },
  detail: { ...typography.footnote, color: colors.text.gray },
});
