import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, Text, View } from 'react-native';
import { colors, radii, spacing, typography } from '../../theme';
import { Orb } from '../orb/Orb';
import type { OrbState } from '../orb/orbStates';
import { BaraPresence } from '../presence/BaraPresence';
import { Aura } from './Aura';
import { auraPhaseAt, auraPhases, type TimeOfDay } from './auraPhases';

/** Karta jako v návrhu 8c (300 × 420): aura, Bára se stavem a čas. */
function AuraCard({ time, state, sentence }: { time: TimeOfDay; state: OrbState; sentence: string }) {
  const clock = `${time.hour}:${String(time.minute).padStart(2, '0')}`;

  return (
    <View style={styles.card}>
      <Aura time={time} />
      <BaraPresence state={state} />
      <Text style={styles.time}>{`${auraPhaseAt(time).word} · ${clock}`}</Text>
      <Text style={styles.sentence}>{sentence}</Text>
    </View>
  );
}

const meta = {
  title: 'Identita/Aura',
  component: AuraCard,
  args: { time: { hour: 7, minute: 12 }, state: 'speaking', sentence: 'Dobré ráno, Franto. Dnes máš dvě zastávky.' },
  parameters: { layout: 'fullscreen' },
} satisfies Meta<typeof AuraCard>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Všech šest fází aury v čase, kdy fáze začíná: malé karty se stejným poměrem jako 8c. */
export const Phases: Story = {
  name: 'Fáze dne',
  render: () => (
    <View style={styles.grid}>
      {auraPhases.map((phase) => {
        const time = { hour: Math.floor(phase.startsAt / 60), minute: phase.startsAt % 60 };

        return (
          <View key={phase.sky} style={styles.mini}>
            <Aura time={time} />
            <Orb size="small" />
            <Text style={styles.time}>{`${phase.word} · ${time.hour}:${String(time.minute).padStart(2, '0')}`}</Text>
          </View>
        );
      })}
    </View>
  ),
};

/** Karty 8c ve stejném čase, stavu a větě jako v návrhu. */
export const Sunrise: Story = {
  name: '8c východ 7:12',
  args: { time: { hour: 7, minute: 12 }, state: 'speaking', sentence: 'Dobré ráno, Franto. Dnes máš dvě zastávky.' },
};
export const Day: Story = { name: '8c den 15:04', args: { time: { hour: 15, minute: 4 }, state: 'silent', sentence: 'Byl jsi u Horákové. Jak to dopadlo?' } };
export const Sunset: Story = {
  name: '8c západ 17:40',
  args: { time: { hour: 17, minute: 40 }, state: 'speaking', sentence: 'Než pojedeš domů: nabídka pro Horákovou čeká na souhlas.' },
};
export const BlueHour: Story = {
  name: '8c modrá hodina 19:30',
  args: { time: { hour: 19, minute: 30 }, state: 'awaitingConsent', sentence: 'Všechno vyřízeno. Ozvu se zítra v sedm.' },
};

const styles = StyleSheet.create({
  grid: { flex: 1, flexDirection: 'row', flexWrap: 'wrap', alignContent: 'flex-start', gap: spacing.m, padding: spacing.l, backgroundColor: colors.fill.surface },
  /** Karta 8c zmenšená na 150 × 210. */
  mini: { width: 150, height: 210, padding: spacing.m, gap: spacing.s, borderRadius: radii.card, overflow: 'hidden', backgroundColor: colors.fill.paper },
  /** Rozměry karty 8c, jen pro srovnání s návrhem. */
  card: {
    margin: spacing.l,
    width: 300,
    height: 420,
    padding: 22,
    gap: spacing.m,
    borderRadius: 32,
    overflow: 'hidden',
    backgroundColor: colors.fill.paper,
  },
  time: { ...typography.caption, color: colors.text.inkSoft, marginTop: spacing.s },
  sentence: { ...typography.heading, color: colors.text.ink },
});
