import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import type { IconName } from '@/ui/icon/icons';
import { colors, drawerSizes, radii, spacing, typography } from '@/ui/theme';

type Props = {
  /** Linková ikona části (`…Line` z registru ikon). */
  icon: IconName;
  /** Název části („Peníze“). */
  title: string;
  /** Počet nebo stav slovy („24 lidí“, „dluží 2 375“); dlaždice bez údaje má jen název. */
  count?: string;
  /** Něco se tu děje (dluh, čeká): tečka v rohu. Slovo nese `count`, tečka ho jen podtrhne. */
  attention?: boolean;
  /** Ťuknutí otevře část. Bez něj dlaždice není tlačítko: jen se čte. */
  onPress?: () => void;
};

/**
 * Dlaždice části Šuplíku (návrh „Dlaždice kategorie“): linková ikona 22, název a počet.
 * Ťukne se na celou dlaždici; čtečka ji čte jako tlačítko s názvem a počtem, když ho má.
 * Dlaždice, která zatím nemá kam vést, je jen čitelný prvek bez role tlačítka.
 */
export function DrawerTile({ icon, title, count, attention = false, onPress }: Props) {
  const label = count === undefined ? title : `${title}, ${count}`;
  const content = (
    <>
      {attention ? <View testID="attentionMarker" style={styles.marker} /> : null}
      <Icon name={icon} size={drawerSizes.drawerTile.iconSize} tint={colors.text.ink} />
      <View style={styles.texts}>
        <Text style={styles.title}>{title}</Text>
        {count === undefined ? null : <Text style={styles.count}>{count}</Text>}
      </View>
    </>
  );

  if (!onPress) {
    return (
      <View accessible accessibilityLabel={label} style={styles.tile}>
        {content}
      </View>
    );
  }

  return (
    <Pressable accessible accessibilityRole="button" accessibilityLabel={label} onPress={onPress} style={styles.tile}>
      {content}
    </Pressable>
  );
}

const { minHeight, marker, markerInset, paddingTop, paddingHorizontal, paddingBottom, textGap } = drawerSizes.drawerTile;

const styles = StyleSheet.create({
  tile: {
    minHeight,
    paddingTop,
    paddingHorizontal,
    paddingBottom,
    gap: spacing.s,
    borderWidth: 1,
    borderColor: colors.line.divider,
    borderRadius: radii.drawerTile,
    backgroundColor: colors.fill.paper,
  },
  marker: {
    position: 'absolute',
    top: markerInset,
    right: markerInset,
    width: marker,
    height: marker,
    borderRadius: marker / 2,
    backgroundColor: colors.marker.attention,
  },
  texts: { gap: textGap },
  title: { ...typography.itemTitle, color: colors.text.ink },
  count: { ...typography.tileCount, color: colors.text.gray },
});
