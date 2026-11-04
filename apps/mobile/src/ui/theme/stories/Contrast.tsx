import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { colors, contrastRatio, radii, spacing, typography } from '..';
import { buttonVariants } from '../../button/buttonVariants';
import { textPairs } from '../colors/textPairs';

const pairs = [
  ...textPairs,
  ...Object.entries(buttonVariants).map(([variant, looks]) => ({ name: `tlačítko ${variant}`, foreground: looks.idle.label, background: looks.idle.background })),
];

/** Každá dovolená dvojice text/podklad s kontrastem; test hlídá aspoň 4.5 : 1. */
export function Contrast() {
  return (
    <ScrollView contentContainerStyle={styles.page}>
      {pairs.map((pair) => (
        <View key={pair.name} style={[styles.pair, { backgroundColor: pair.background }]}>
          <Text style={[styles.label, { color: pair.foreground }]}>{pair.name}</Text>
          <Text style={[styles.ratio, { color: pair.foreground }]}>{`${contrastRatio(pair.foreground, pair.background).toFixed(2)} : 1`}</Text>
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
    borderColor: colors.line,
  },
  label: { ...typography.callout, flex: 1 },
  ratio: { ...typography.calloutStrong },
});
