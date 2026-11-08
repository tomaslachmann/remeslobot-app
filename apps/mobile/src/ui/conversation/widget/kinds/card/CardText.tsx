import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, typography } from '../../../../theme';
import type { CardContent } from './cardContent';

/**
 * Text v kartě: nadpis a ukázka obsahu („Dobrý den, posílám fakturu…“). `spoken`: co místo ukázky
 * řekne čtečka, stejně jako u hlavičky (`CardHeader`).
 */
export function CardText({ title, body, spoken }: NonNullable<CardContent['text']>) {
  return (
    <View style={styles.text}>
      {title ? <Text style={styles.title}>{title}</Text> : null}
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
