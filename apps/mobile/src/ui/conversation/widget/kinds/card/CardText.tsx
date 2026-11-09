import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, typography } from '@/ui/theme';
import type { CardContent } from './cardContent';

/**
 * Text v kartě: nadpis a ukázka obsahu („Dobrý den, posílám fakturu…“). `spokenTitle` a `spoken`: co místo
 * nadpisu a ukázky řekne čtečka, stejně jako u hlavičky (`CardHeader`).
 */
export function CardText({ title, spokenTitle, body, spoken }: NonNullable<CardContent['text']>) {
  return (
    <View style={styles.text}>
      {title ? (
        <Text accessible={spokenTitle ? true : undefined} accessibilityLabel={spokenTitle} style={styles.title}>
          {title}
        </Text>
      ) : null}
      <Text accessible={spoken ? true : undefined} accessibilityLabel={spoken} style={styles.body}>
        {body}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  text: { gap: spacing.xs, paddingVertical: spacing.ml, paddingHorizontal: spacing.l },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  body: { ...typography.footnote, color: colors.text.inkSoft },
});
