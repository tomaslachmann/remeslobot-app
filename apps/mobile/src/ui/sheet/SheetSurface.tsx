import type { ReactNode } from 'react';
import { Animated, Pressable, ScrollView, StyleSheet, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { colors, radii, shadows, sheetSizes } from '@/ui/theme';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { SheetHeader, SheetTitle } from './SheetHeader';
import { useSheetRise } from './useSheetRise';

export type SheetSurfaceProps = {
  title: string;
  /** Zavření: tlačítko, ťuknutí do ztmavlého rozhovoru a gesto čtečky. */
  onClose: () => void;
  children?: ReactNode;
};

/**
 * Povrch spodního listu (návrh „Spodní list · hlavička“, Šuplík): ztmavení přes rozhovor a list,
 * který vyjede zespodu, nahoře úchyt, nadpis 30 a zavření. Sám nic nativně neprezentuje: vyplní
 * místo, které dostane. Nad obrazovkou ho drží `BottomSheet` (vlastní `Modal`), nebo průhledná
 * trasa navigace (vstup do šuplíku, #878); obojí naráz by byly dva modály přes sebe.
 *
 * List nepřeroste obrazovku: posouvá se obsah, úchyt se zavřením zůstává na místě; při velkém písmu
 * se s obsahem posouvá i nadpis. Čtečka zůstane v listu, dokud je otevřený.
 */
export function SheetSurface({ title, onClose, children }: SheetSurfaceProps) {
  const { translateY, scrimOpacity } = useSheetRise();
  const { bottom } = useSafeAreaInsets();
  const large = useLargeText();

  return (
    <View style={styles.screen}>
      <Animated.View style={[styles.scrim, { opacity: scrimOpacity }]}>
        {/* Ztmavlý rozhovor zavře list ťuknutím; čtečka zavírá tlačítkem nebo gestem zpět. */}
        <Pressable accessible={false} accessibilityElementsHidden importantForAccessibility="no-hide-descendants" onPress={onClose} style={styles.fill} />
      </Animated.View>
      <Animated.View accessibilityViewIsModal onAccessibilityEscape={onClose} style={[styles.sheet, { transform: [{ translateY }] }]}>
        <View style={styles.header}>
          <SheetHeader title={title} onClose={onClose} titleInContent={large} />
        </View>
        {/* Ťuknutí na volbu projde i s vytaženou klávesnicí; krátký obsah se netahá. */}
        <ScrollView
          alwaysBounceVertical={false}
          keyboardShouldPersistTaps="handled"
          style={styles.scroll}
          contentContainerStyle={[styles.content, { paddingBottom: sheetSizes.paddingBottom + bottom }]}
        >
          {large ? <SheetTitle title={title} /> : null}
          {children}
        </ScrollView>
      </Animated.View>
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, justifyContent: 'flex-end' },
  scrim: { ...StyleSheet.absoluteFill, backgroundColor: colors.fill.scrim },
  fill: { flex: 1 },
  sheet: {
    // Strop výšky: nad listem zůstane kus ztmavlého rozhovoru a stavový řádek.
    maxHeight: '90%',
    backgroundColor: colors.fill.paper,
    borderTopLeftRadius: radii.sheet,
    borderTopRightRadius: radii.sheet,
    boxShadow: [shadows.sheet],
    paddingTop: sheetSizes.paddingTop,
  },
  header: { paddingHorizontal: sheetSizes.paddingHorizontal, paddingBottom: sheetSizes.gap },
  // Posuvná část je přes celou šířku listu, ať stíny obsahu neořízne její okraj.
  scroll: { flexGrow: 0, flexShrink: 1 },
  content: { paddingHorizontal: sheetSizes.paddingHorizontal, gap: sheetSizes.gap },
});
