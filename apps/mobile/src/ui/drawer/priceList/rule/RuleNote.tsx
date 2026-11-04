import { StyleSheet, Text, View } from 'react-native';
import { colors, radii, spacing, typography } from '../../../theme';

type Props = {
  /** Věta řemeslníka jeho slovy, bez uvozovek („Práci počítám do celé hodiny nahoru.“). */
  sentence: string;
  /** Odkud ho Bára zná („naučila se 29. 10. u Svobody“). */
  origin: string;
};

/**
 * Pravidlo k ceníku (návrh „Ceník a pravidlo“, v kódu `Rule`): věta tvými slovy v uvozovkách
 * a pod ní původ. Čtečka přečte větu i původ jako jeden celek.
 */
export function RuleNote({ sentence, origin }: Props) {
  return (
    <View accessible accessibilityLabel={`${sentence} ${origin}`} style={styles.rule}>
      <Text style={styles.sentence}>{`„${sentence}“`}</Text>
      <Text style={styles.origin}>{origin}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  rule: { gap: spacing.xxs, paddingVertical: spacing.ml, paddingHorizontal: spacing.l, borderRadius: radii.panel, backgroundColor: colors.fill.surfaceSoft },
  sentence: { ...typography.calloutStrong, color: colors.text.ink },
  origin: { ...typography.origin, color: colors.text.gray },
});
