import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { colors, spacing, typography, type TypographyRole } from '..';

/** Ukázková věta s háčky a čárkami, ať je vidět, že se diakritika neusekne. */
const sample = 'Účet je hotový. Žluťoučký kůň.';

/** Typografická škála v systémovém písmu (SF Pro na iOS, Roboto na Androidu). */
export function TypeScale() {
  return (
    <ScrollView contentContainerStyle={styles.page}>
      {(Object.keys(typography) as TypographyRole[]).map((role) => (
        <View key={role} style={styles.row}>
          <Text style={styles.meta}>{`${role} · ${typography[role].fontSize}/${typography[role].lineHeight} · ${typography[role].fontWeight}`}</Text>
          <Text style={[typography[role], styles.sample]}>{sample}</Text>
        </View>
      ))}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  page: { gap: spacing.xl, paddingBottom: spacing.xxl },
  row: { gap: spacing.xxs },
  meta: { ...typography.footnote, color: colors.text.gray },
  sample: { color: colors.text.ink },
});
