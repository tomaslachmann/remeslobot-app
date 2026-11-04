import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { colors, controlSizes, radii, spacing, typography, type ControlSize } from '..';
import { Group } from './Swatch';

/** Velikosti ovládání L / M / S, poloměry a rozestupy z návrhu. */
export function Sizes() {
  return (
    <ScrollView contentContainerStyle={styles.page}>
      <Group title="Ovládání" note="L 52 je výška dotyku hlavní akce; vždy plně zaoblené.">
        {(Object.keys(controlSizes) as ControlSize[]).map((size) => (
          <View
            key={size}
            style={[styles.control, { height: controlSizes[size].height, paddingHorizontal: controlSizes[size].paddingHorizontal }]}
          >
            <Text style={[styles.controlLabel, { fontSize: controlSizes[size].fontSize }]}>{`${size} ${controlSizes[size].height}`}</Text>
          </View>
        ))}
      </Group>
      <Group title="Poloměry" note="Zaškrtávátko, dlaždice, pole, skupina, karta, list.">
        <View style={styles.wrap}>
          {Object.entries(radii)
            .filter(([name]) => name !== 'pill')
            .map(([name, radius]) => (
              <View key={name} style={[styles.radius, { borderRadius: radius }]}>
                <Text style={styles.meta}>{`${name} ${radius}`}</Text>
              </View>
            ))}
        </View>
      </Group>
      <Group title="Rozestupy" note="Okraj obrazovky je 24.">
        {Object.entries(spacing).map(([name, space]) => (
          <View key={name} style={styles.spaceRow}>
            <View style={[styles.space, { width: space }]} />
            <Text style={styles.meta}>{`${name} ${space}`}</Text>
          </View>
        ))}
      </Group>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  page: { paddingBottom: spacing.xxl },
  control: { alignSelf: 'flex-start', justifyContent: 'center', borderRadius: radii.pill, backgroundColor: colors.fill.ink },
  controlLabel: { fontWeight: typography.control.fontWeight, color: colors.text.onInk },
  wrap: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
  radius: { width: 96, height: 72, padding: spacing.s, justifyContent: 'flex-end', backgroundColor: colors.fill.surface },
  spaceRow: { flexDirection: 'row', alignItems: 'center', gap: spacing.m },
  space: { height: spacing.l, backgroundColor: colors.fill.ink },
  meta: { ...typography.footnote, color: colors.text.gray },
});
