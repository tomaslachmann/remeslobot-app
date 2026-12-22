import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { colors, minimumTouchTarget, spacing, typography, widgetSizes } from '@/ui/theme';
import { DateTile } from '@/ui/calendar/dateTile/DateTile';
import type { DayLookName } from '@/ui/calendar/dateTile/dayLooks';

type Props = {
  when: DayLookName;
  /** Popisek a číslo v dlaždici a jejich pořadí ({@link DateTile}). */
  tile: { readonly label: string; readonly number: string; readonly order?: 'labelFirst' | 'numberFirst' };
  /** Celý řádek větou pro čtečku, datum slovy („pondělí 2. listopadu, od 7:00 do 17:00“). */
  spoken: string;
  /** Malý popisek nad hlavním řádkem, co řádek v kartě znamená („Čas zůstane“); bez něj není. Do `spoken` ho dává ten, kdo řádek skládá. */
  caption?: string;
  /** Hlavní řádek („7:00–17:00“, „Pokládka · koupelna“). */
  title: string;
  /** Šedý popisek pod ním; bez něj řádek nemá druhý řádek. */
  detail?: string;
  /** Ťuknutí otevře detail (#606); bez něj se řádek jen čte. */
  onPress?: () => void;
  /** Co ťuknutí udělá, pro čtečku („Otevře detail volného času“). */
  hint?: string;
  /** Řádek rozbaluje a sbaluje seznam pod sebou (den s víc termíny, #606): šipka vpravo a stav pro čtečku; bez něj není. */
  expanded?: boolean;
};

/**
 * Řádek s datem v kartě bloku (návrh 7f, volná okna a historie): dlaždice dne, hlavní řádek
 * a šedý popisek. Čtečka přečte řádek jako jeden celek větou, kterou podá blok; s `onPress` je celý řádek
 * tlačítko (detail volného okna a termínů dne, #606).
 */
export function DateRow({ when, tile, spoken, caption, title, detail, onPress, hint, expanded }: Props) {
  return (
    <Pressable accessible accessibilityRole={onPress ? 'button' : undefined} accessibilityLabel={spoken} accessibilityHint={onPress ? hint : undefined} accessibilityState={expanded === undefined ? undefined : { expanded }} onPress={onPress} style={styles.row}>
      <DateTile when={when} {...tile} />
      <View style={styles.texts}>
        {caption ? <Text style={styles.caption}>{caption}</Text> : null}
        <Text style={styles.title}>{title}</Text>
        {detail ? <Text style={styles.detail}>{detail}</Text> : null}
      </View>
      {expanded === undefined ? null : (
        <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          <Icon name={expanded ? 'caretUp' : 'caretDown'} size={widgetSizes.headerIconSize} tint={colors.text.gray} />
        </View>
      )}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: {
    minHeight: minimumTouchTarget,
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.ml,
    paddingVertical: spacing.ml,
    paddingHorizontal: spacing.l,
  },
  texts: { flex: 1 },
  caption: { ...typography.caption, color: colors.text.gray },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  detail: { ...typography.footnote, color: colors.text.gray },
});
