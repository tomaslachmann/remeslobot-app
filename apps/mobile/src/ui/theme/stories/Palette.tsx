import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { colors, radii, spacing, typography } from '..';
import { peopleColors, peopleHues } from '../colors/people';
import { statusColors, type Status } from '../colors/status';
import { Group, Swatch } from './Swatch';

/** Slovo ke stavu jen pro ukázku; stav má v aplikaci vždy slovo (8b, pravidlo 3). */
const statusWords: Record<Status, string> = { attention: 'Pozor', done: 'Hotovo', irreversible: 'Nevratné' };

/** Paleta po rolích jako v návrhu 8a: Základ, Bára, Lidé, Stavy. */
export function Palette() {
  return (
    <ScrollView contentContainerStyle={styles.page}>
      <Group title="Základ" note="80 % plochy. Text, linky, plochy.">
        <Swatch name="Inkoust" color={colors.ink} note="text, primary, ikony" />
        <Swatch name="Šedá" color={colors.gray} note="popisky, nejsvětlejší text" />
        <Swatch name="Linka" color={colors.line} note="oddělovače, okraje karet" />
        <Swatch name="Plocha" color={colors.surface} note="secondary, štítky" />
        <Swatch name="Papír" color={colors.paper} note="pozadí, karty" />
      </Group>
      <Group title="Stavy ovládání" note="Odstíny Základu pro stisk, vypnutí a okraje.">
        <Swatch name="Měkký inkoust" color={colors.inkSoft} note="věta pod nadpisem" />
        <Swatch name="Inkoust při stisku" color={colors.inkPressed} />
        <Swatch name="Plocha při stisku" color={colors.surfacePressed} />
        <Swatch name="Měkká plocha" color={colors.surfaceSoft} note="vyplněné pole" />
        <Swatch name="Okraj pole" color={colors.controlLine} />
        <Swatch name="Okraj zaškrtávátka" color={colors.checkboxLine} />
        <Swatch name="Vypnuté" color={colors.disabled} />
        <Swatch name="Vypnutý text" color={colors.disabledText} />
      </Group>
      <Group title="Bára" note="Do 5 %. Žár nikdy na tlačítku ani na čísle.">
        <Swatch name="Žár" color={colors.bara.ember} note="koule, poslech, čára „teď“" />
        <Swatch name="Tmavý Žár" color={colors.bara.emberDark} note="text „poslouchá“, „mluví“" />
      </Group>
      <Group title="Lidé" note="Kolem 15 %. Šest chladných odstínů; text je tmavý odstín téže barvy.">
        <View style={styles.people}>
          {peopleColors.map((color, index) => (
            <View key={peopleHues[index]} style={[styles.person, { backgroundColor: color.background }]}>
              <Text style={[styles.personHue, { color: color.foreground }]}>{peopleHues[index]}°</Text>
            </View>
          ))}
        </View>
      </Group>
      <Group title="Stavy" note="Tři. Vždy s textem, nikdy jen barvou.">
        {Object.entries(statusColors).map(([status, color]) => (
          <View key={status} style={[styles.status, { backgroundColor: color.background }]}>
            <Text style={[styles.statusWord, { color: color.foreground }]}>{statusWords[status as Status]}</Text>
            <Text style={styles.statusHex}>{`${color.foreground} na ${color.background}`}</Text>
          </View>
        ))}
      </Group>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  page: { paddingBottom: spacing.xxl },
  people: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
  person: { width: 96, height: 52, borderRadius: radii.tile, alignItems: 'center', justifyContent: 'center' },
  personHue: { ...typography.calloutStrong },
  status: { gap: spacing.xxs, paddingVertical: spacing.m, paddingHorizontal: spacing.ml, borderRadius: radii.field },
  statusWord: { ...typography.calloutStrong },
  statusHex: { ...typography.footnote, color: colors.inkSoft },
});
