import { StyleSheet, Text, View } from 'react-native';
import { Icon } from '../../../../icon/Icon';
import { Badge } from '../../../../status/badge/Badge';
import { colors, spacing, typography, widgetSizes } from '../../../../theme';
import type { CardContent } from './cardContent';

/** Hlavička karty: ikona, název a odznak stavu vpravo. `spoken`: co místo názvu řekne čtečka. */
export function CardHeader({ icon, title, badge, spoken }: NonNullable<CardContent['header']>) {
  return (
    <View style={styles.header}>
      {icon ? <Icon name={icon} size={widgetSizes.headerIconSize} tint={colors.text.ink} /> : null}
      <Text accessible={spoken ? true : undefined} accessibilityLabel={spoken} style={styles.title}>
        {title}
      </Text>
      {badge ? <Badge kind={badge} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.s,
    paddingTop: spacing.ml,
    paddingHorizontal: spacing.l,
    paddingBottom: spacing.xs,
  },
  title: { ...typography.choice, flex: 1, color: colors.text.ink },
});
