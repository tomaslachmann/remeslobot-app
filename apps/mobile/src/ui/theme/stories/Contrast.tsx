import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { colors, contrastRatio, radii, spacing, textColorStyle, typography } from '..';
import { buttonTextPairs } from '@/ui/controls/button/buttonTextPairs';
import { textPairs } from '@/ui/theme/colors/textPairs';

const pairs = [...textPairs, ...buttonTextPairs];

/** Každá dovolená dvojice text/podklad s kontrastem; test hlídá aspoň 4.5 : 1. */
export function Contrast() {
  return (
    <ScrollView contentContainerStyle={styles.page}>
      {pairs.map((pair) => (
        <View key={pair.name} style={[styles.pair, { backgroundColor: pair.background }]}>
          <Text style={[styles.label, textColorStyle(pair.foreground)]}>{pair.name}</Text>
          <Text style={[styles.ratio, textColorStyle(pair.foreground)]}>{`${contrastRatio(pair.foreground, pair.background).toFixed(2)} : 1`}</Text>
        </View>
      ))}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  page: { gap: spacing.s, paddingBottom: spacing.xxl },
  pair: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    gap: spacing.m,
    padding: spacing.m,
    borderRadius: radii.field,
    borderWidth: 1,
    borderColor: colors.line.divider,
  },
  label: { ...typography.callout, flex: 1 },
  ratio: { ...typography.calloutStrong },
});
