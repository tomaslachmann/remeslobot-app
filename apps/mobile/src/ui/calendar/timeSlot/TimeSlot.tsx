import { StyleSheet, Text, View } from 'react-native';
import { calendarSizes, colors, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import { slotLooks, slotOutline, type SlotLookName } from '@/ui/calendar/slotLook/slotLooks';

type Props = {
  /** Začátek a konec („7:30“, „14:00“). */
  start: string;
  end: string;
  /** Kdo („Horáková“). */
  title: string;
  /** Co („Pokládka vinylu · práce“). */
  detail?: string;
  /** Totéž, jak to řekne čtečka („Pokládka vinylu, práce“); bez něj přečte `detail`. */
  spokenDetail?: string;
  look: SlotLookName;
};

/**
 * Termín v dni (návrh 7f, „Co mám zítra?“): vlevo začátek a konec, vpravo plocha s tím, kdo
 * a co. Domluvený termín má plný podklad, návrh obrys a slovo „návrh“. Čtečka přečte termín
 * jako jeden celek: „od 13:00 do 14:00, Horáková, …“.
 */
export function TimeSlot({ start, end, title, detail, spokenDetail = detail, look }: Props) {
  const tone = slotLooks[look];
  const spoken = [`od ${start} do ${end}`, title, spokenDetail, tone.note].filter(Boolean).join(', ');

  return (
    <View accessible accessibilityLabel={spoken} style={styles.row}>
      <View style={styles.times}>
        <Text style={styles.start}>{start}</Text>
        <Text style={styles.end}>{end}</Text>
      </View>
      <View style={[styles.tile, { backgroundColor: tone.fill }, slotOutline(tone)]}>
        <Text style={[styles.title, textColorStyle(tone.title)]}>{title}</Text>
        {detail ? <Text style={[styles.detail, textColorStyle(tone.detail)]}>{detail}</Text> : null}
        {tone.note ? <Text style={[styles.note, textColorStyle(tone.detail)]}>{tone.note}</Text> : null}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', gap: spacing.ml, paddingVertical: spacing.s, paddingHorizontal: spacing.l },
  times: { minWidth: calendarSizes.timeColumn },
  start: { ...typography.calloutStrong, color: colors.text.ink },
  end: { ...typography.note, color: colors.text.gray },
  tile: { flex: 1, borderRadius: radii.field, paddingVertical: spacing.m, paddingHorizontal: spacing.ml },
  title: typography.calloutStrong,
  detail: typography.footnote,
  note: typography.caption,
});
