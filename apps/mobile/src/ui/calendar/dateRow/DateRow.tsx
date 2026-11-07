import { StyleSheet, Text, View } from 'react-native';
import { colors, minimumTouchTarget, spacing, typography } from '../../theme';
import { DateTile } from '../dateTile/DateTile';
import type { DayLookName } from '../dateTile/dayLooks';

type Props = {
  when: DayLookName;
  /** Popisek a číslo v dlaždici a jejich pořadí ({@link DateTile}). */
  tile: { readonly label: string; readonly number: string; readonly order?: 'labelFirst' | 'numberFirst' };
  /** Datum pro čtečku celými slovy („pondělí 2. listopadu“). */
  spokenDate: string;
  /** Hlavní řádek („7:00–17:00“, „Pokládka · koupelna“). */
  title: string;
  /** Šedý popisek pod ním; bez něj řádek nemá druhý řádek. */
  detail?: string;
};

/**
 * Řádek s datem v kartě bloku (návrh 7f, volná okna a historie): dlaždice dne, hlavní řádek
 * a šedý popisek. Nic se tu neťuká; čtečka přečte datum slovy a oba řádky jako jeden celek.
 */
export function DateRow({ when, tile, spokenDate, title, detail }: Props) {
  return (
    <View accessible accessibilityLabel={[spokenDate, title, detail].filter(Boolean).join(', ')} style={styles.row}>
      <DateTile when={when} {...tile} />
      <View style={styles.texts}>
        <Text style={styles.title}>{title}</Text>
        {detail ? <Text style={styles.detail}>{detail}</Text> : null}
      </View>
    </View>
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
  title: { ...typography.calloutStrong, color: colors.text.ink },
  detail: { ...typography.footnote, color: colors.text.gray },
});
