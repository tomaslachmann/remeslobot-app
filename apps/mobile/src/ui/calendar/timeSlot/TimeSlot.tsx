import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { calendarSizes, colors, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import { slotLookOf, slotOutline, type SlotLookName } from '@/ui/calendar/slotLook/slotLooks';

type Props = {
  /** Začátek a konec („7:30“, „14:00“); volno mezi termíny ukazuje jen začátek. */
  start: string;
  end?: string;
  /** Kdo a kde („Svoboda · Bubeneč“), u volna co („Volno do večera“). */
  title: string;
  /** Totéž, jak to řekne čtečka („Svoboda, Bubeneč“); bez něj přečte `title`. */
  spokenTitle?: string;
  /** Co („Pokládka vinylu · práce“). */
  detail?: string;
  /** Totéž, jak to řekne čtečka („Pokládka vinylu, práce“); bez něj přečte `detail`. */
  spokenDetail?: string;
  look: SlotLookName;
  /** Čí termín je: plocha v jeho barvě a s iniciálou avatar (návrh 7f); bez něj vzhled jen podle stavu. */
  person?: { readonly id: string; readonly initial?: string };
  /** Ťuknutí otevře detail (#606); bez něj se řádek jen čte. */
  onPress?: () => void;
  /** Co ťuknutí udělá, pro čtečku („Otevře detail termínu“). */
  hint?: string;
  /** Hustota: `compact` je řádek pod jiným obsahem (rozbalený den v týdnu a měsíci), nízký box a menší mezery jako v návrhu; výchozí je denní blok. */
  density?: 'regular' | 'compact';
};

/**
 * Termín v dni (návrh 7f, „Co mám zítra?“): vlevo začátek a konec, vpravo plocha s tím, kdo
 * a co, u člověka s iniciálou jeho avatar. Domluvený termín má plný podklad, návrh obrys
 * a slovo „návrh“, volno šedou plochu se šedým začátkem a obyčejným textem. Čtečka přečte termín jako jeden celek: „od 13:00 do
 * 14:00, Horáková, …“. S `onPress` je celý řádek tlačítko (detail termínu, #606).
 */
export function TimeSlot({ start, end, title, spokenTitle = title, detail, spokenDetail = detail, look, person, onPress, hint, density = 'regular' }: Props) {
  // Při velkém písmu je plocha vedle sloupce s časem tak úzká, že se jméno láme po písmenech: čas jde nad plochu a ta má celou šířku.
  const stacked = useLargeText();
  const compact = density === 'compact';
  const tone = slotLookOf(look, person?.id);
  const spoken = [end === undefined ? `od ${start}` : `od ${start} do ${end}`, spokenTitle, spokenDetail, tone.note].filter(Boolean).join(', ');

  return (
    <Pressable accessible accessibilityRole={onPress ? 'button' : undefined} accessibilityLabel={spoken} accessibilityHint={onPress ? hint : undefined} onPress={onPress} style={[styles.row, compact && styles.rowCompact, stacked && styles.rowStacked]}>
      <View style={[styles.times, stacked && styles.timesStacked]}>
        <Text style={[styles.start, textColorStyle(tone.title)]}>{start}</Text>
        {end === undefined ? null : <Text style={styles.end}>{end}</Text>}
      </View>
      <View style={[styles.tile, compact && styles.tileCompact, { backgroundColor: tone.fill }, slotOutline(tone)]}>
        {person?.initial ? (
          // Jméno řekne celý termín, avatar je pro oko.
          <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
            <Avatar kind="person" personId={person.id} initials={person.initial} name={title} size="small" ring="paper" />
          </View>
        ) : null}
        <View style={styles.text}>
          <Text style={[typography[tone.titleType], textColorStyle(tone.title)]}>{title}</Text>
          {detail ? <Text style={[styles.detail, textColorStyle(tone.detail)]}>{detail}</Text> : null}
          {tone.note ? <Text style={[styles.note, textColorStyle(tone.detail)]}>{tone.note}</Text> : null}
        </View>
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', gap: spacing.ml, paddingVertical: spacing.s, paddingHorizontal: spacing.l },
  rowCompact: { paddingVertical: spacing.xs },
  rowStacked: { flexDirection: 'column', gap: spacing.xs },
  times: { minWidth: calendarSizes.timeColumn },
  timesStacked: { flexDirection: 'row', gap: spacing.s },
  start: typography.calloutStrong,
  end: { ...typography.note, color: colors.text.gray },
  tile: { flex: 1, flexDirection: 'row', alignItems: 'center', gap: spacing.m, borderRadius: radii.field, paddingVertical: spacing.m, paddingHorizontal: spacing.ml },
  tileCompact: { paddingVertical: spacing.sm },
  text: { flex: 1 },
  detail: typography.footnote,
  note: typography.caption,
});
