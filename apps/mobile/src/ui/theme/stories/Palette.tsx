import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { colors, radii, spacing, textColorStyle, typography } from '..';
import { emberTokenSwatch } from '@/ui/theme/colors/ember';
import { peopleColors, peopleHues } from '@/ui/theme/colors/people';
import type { Status } from '@/ui/theme/colors/status';
import { Group, Swatch } from './Swatch';

/** Slovo ke stavu jen pro ukázku; stav má v aplikaci vždy slovo (8b, pravidlo 3). */
const statusWords: Record<Status, string> = { attention: 'Pozor', done: 'Hotovo', irreversible: 'Nevratné' };

/** Paleta po rolích: text, výplně, okraje, vypnuté, Bára, lidé a stavy (návrh 8a). */
export function Palette() {
  return (
    <ScrollView contentContainerStyle={styles.page}>
      <Group title="Text" note="Jen tyto barvy smí mít text; každá má ověřený kontrast aspoň 4.5 : 1.">
        <Swatch name="Inkoust" swatch={colors.text.ink} note="text, ikony" />
        <Swatch name="Měkký inkoust" swatch={colors.text.inkSoft} note="věta pod nadpisem" />
        <Swatch name="Šedá" swatch={colors.text.gray} note="popisky, nejsvětlejší text" />
        <Swatch name="Na inkoustu" swatch={colors.text.onInk} note="text primary" />
        <Swatch name="Na inkoustu tlumeně" swatch={colors.text.onInkSoft} note="zkratka dne v dlaždici dneška" />
      </Group>
      <Group title="Výplně" note="Základ: 80 % plochy. Tlačítka barvu nemají, primary je inkoust.">
        <Swatch name="Papír" swatch={colors.fill.paper} note="pozadí, karty" />
        <Swatch name="Plocha" swatch={colors.fill.surface} note="secondary, štítky" />
        <Swatch name="Plocha při stisku" swatch={colors.fill.surfacePressed} />
        <Swatch name="Měkká plocha" swatch={colors.fill.surfaceSoft} note="vyplněné pole" />
        <Swatch name="Inkoust" swatch={colors.fill.ink} note="primary" />
        <Swatch name="Inkoust při stisku" swatch={colors.fill.inkPressed} />
        <Swatch name="Dráha" swatch={colors.fill.track} note="vypnutý přepínač" />
        <Swatch name="Značka Pozor" swatch={colors.marker.attention} note="tečka na dlaždici Šuplíku, vždy vedle slova" />
      </Group>
      <Group title="Okraje" note="Nikdy text.">
        <Swatch name="Linka" swatch={colors.line.divider} note="oddělovače, okraje karet" />
        <Swatch name="Okraj pole" swatch={colors.line.control} />
        <Swatch name="Okraj zaškrtávátka" swatch={colors.line.checkbox} />
        <Swatch name="Silný okraj" swatch={colors.line.strong} note="aktivní pole, outline" />
        <Swatch name="Okraj chyby" swatch={colors.line.irreversible} note="pole s chybou" />
        <Swatch name="Okraj prázdného stavu" swatch={colors.line.empty} note="čárkovaný" />
      </Group>
      <Group title="Vypnuté" note="Bez požadavku na kontrast (WCAG 1.4.3).">
        <Swatch name="Vypnuté" swatch={colors.disabled.fill} />
        <Swatch name="Vypnutý text" swatch={colors.disabled.text} />
        <Swatch name="Vypnutý okraj" swatch={colors.disabled.line} note="outline" />
      </Group>
      <Group title="Bára" note="Do 5 %. Žár nikdy na tlačítku ani na čísle.">
        <Swatch name="Žár" swatch={emberTokenSwatch(colors.bara.ember)} note="koule, poslech, čára „teď“" />
      </Group>
      <Group title="Lidé" note="Kolem 15 %. Šest chladných odstínů; text je tmavý odstín téže barvy.">
        <View style={styles.people}>
          {peopleColors.map((color, index) => (
            <View key={peopleHues[index]} style={[styles.person, { backgroundColor: color.background }]}>
              <Text style={[styles.personHue, textColorStyle(color.foreground)]}>{peopleHues[index]}°</Text>
            </View>
          ))}
        </View>
      </Group>
      <Group title="Stavy" note="Tři. Vždy s textem, nikdy jen barvou.">
        {Object.entries(colors.status).map(([status, color]) => (
          <View key={status} style={[styles.status, { backgroundColor: color.background }]}>
            <Text style={[styles.statusWord, textColorStyle(color.foreground)]}>{statusWords[status as Status]}</Text>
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
  statusHex: { ...typography.footnote, color: colors.text.inkSoft },
});
