import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, Text, View } from 'react-native';
import { colors, radii, spacing, typography } from '@/ui/theme';
import { Orb } from '@/ui/identity/orb/Orb';
import type { OrbState } from '@/ui/identity/orb/orbStates';
import { BaraPresence } from '@/ui/identity/presence/BaraPresence';
import { Aura } from './Aura';
import { auraAt } from './auraAt';
import { auraPhases } from './auraPhases';
import { prague, sunTimes } from './sun/sunTimes';

/** Den v Praze, kdy slunce podle NOAA vychází v 7:01 a zapadá v 17:30: skoro přesně den pruhu 8c. */
const stripDay = '2026-02-21';

/** Okamžik v Praze (SEČ) ve dni `day`. */
const inPrague = (day: string, clock: string) => new Date(`${day}T${clock}:00+01:00`);

/** Celá obrazovka s aurou jako v kartě 8c: Bára se stavem, čas a věta. */
function AuraScreen({ at, state, label, sentence }: { at: Date; state: OrbState; label: string; sentence: string }) {
  return (
    <View style={styles.screen}>
      <Aura at={at} />
      <BaraPresence state={state} />
      <Text style={styles.label}>{label}</Text>
      <Text style={styles.sentence}>{sentence}</Text>
    </View>
  );
}

/** Malá obrazovka s aurou v okamžiku `at` a popiskem. */
function AuraTile({ at, caption }: { at: Date; caption: string }) {
  return (
    <View style={styles.tile}>
      <Aura at={at} />
      <Orb size="small" />
      <Text style={styles.caption}>{caption}</Text>
    </View>
  );
}

const meta = {
  title: 'Identita/Aura',
  component: AuraScreen,
  args: { at: inPrague(stripDay, '07:12'), state: 'speaking', label: 'Ráno · 7:12', sentence: 'Dobré ráno, Franto. Dnes máš dvě zastávky.' },
  parameters: { layout: 'fullscreen' },
} satisfies Meta<typeof AuraScreen>;

export default meta;

type Story = StoryObj<typeof meta>;

const clock = (at: Date) => at.toLocaleTimeString('cs-CZ', { hour: 'numeric', minute: '2-digit', timeZone: 'Europe/Prague' });

/** Šest fází v jejich bodech dne 21. 2. (čistá obloha fáze, bez prolnutí). */
export const Phases: Story = {
  name: 'Fáze dne',
  render: () => {
    const sun = sunTimes(inPrague(stripDay, '12:00').getTime(), prague);

    return (
      <View style={styles.grid}>
        {auraPhases.slice(0, 6).map((phase) => {
          const at = new Date(phase.at(sun));

          return <AuraTile key={phase.sky} at={at} caption={`${phase.word} · ${clock(at)}`} />;
        })}
      </View>
    );
  },
};

/** Plynulý den 21. 2. po dvou hodinách: oblohy se mezi fázemi prolínají. */
export const Day: Story = {
  name: 'Den po dvou hodinách',
  render: () => (
    <View style={styles.grid}>
      {['06:00', '08:00', '10:00', '12:00', '14:00', '16:00', '18:00', '20:00', '22:00'].map((time) => {
        const at = inPrague(stripDay, time);
        const blend = auraAt(at);

        return <AuraTile key={time} at={at} caption={`${time} · ${blend.from.word} → ${blend.to.word} ${Math.round(blend.mix * 100)} %`} />;
      })}
    </View>
  ),
};

/** Tentýž čas v zimě a v létě: v zimě začne modrá hodina dřív (8c). */
export const Seasons: Story = {
  name: '18:00 v zimě a v létě',
  render: () => (
    <View style={styles.grid}>
      <AuraTile at={new Date('2026-12-21T18:00:00+01:00')} caption="21. 12. · 18:00" />
      <AuraTile at={new Date('2026-03-20T18:00:00+01:00')} caption="20. 3. · 18:00" />
      <AuraTile at={new Date('2026-06-21T18:00:00+02:00')} caption="21. 6. · 18:00" />
    </View>
  ),
};

/** Karty 8c ve stejném čase, stavu, popisku a větě jako v návrhu (21. 2., den pruhu 8c). */
export const Sunrise: Story = { name: '8c ráno 7:12' };
export const Afternoon: Story = {
  name: '8c přes den 15:04',
  args: { at: inPrague(stripDay, '15:04'), state: 'silent', label: 'Přes den · 15:04', sentence: 'Byl jsi u Horákové. Jak to dopadlo?' },
};
export const Sunset: Story = {
  name: '8c západ 17:40',
  args: { at: inPrague(stripDay, '17:40'), state: 'speaking', label: 'Západ · 17:40', sentence: 'Než pojedeš domů: nabídka pro Horákovou čeká na souhlas.' },
};
export const BlueHour: Story = {
  name: '8c večer 19:30',
  args: { at: inPrague(stripDay, '19:30'), state: 'awaitingConsent', label: 'Večer · 19:30', sentence: 'Všechno vyřízeno. Ozvu se zítra v sedm.' },
};

const styles = StyleSheet.create({
  screen: { flex: 1, padding: spacing.screen, gap: spacing.m, backgroundColor: colors.fill.paper },
  label: { ...typography.caption, color: colors.text.inkSoft, marginTop: spacing.s },
  sentence: { ...typography.sentence, color: colors.text.ink },
  grid: { flex: 1, flexDirection: 'row', flexWrap: 'wrap', alignContent: 'flex-start', gap: spacing.m, padding: spacing.l, backgroundColor: colors.fill.surface },
  /** Obrazovka telefonu zmenšená na 110 × 230. */
  tile: { width: 110, height: 230, padding: spacing.s, gap: spacing.s, borderRadius: radii.tile, overflow: 'hidden', backgroundColor: colors.fill.paper },
  caption: { ...typography.caption, color: colors.text.inkSoft },
});
