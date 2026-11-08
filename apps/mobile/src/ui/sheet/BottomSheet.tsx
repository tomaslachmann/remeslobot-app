import type { ReactNode } from 'react';
import { Animated, Modal, Pressable, StyleSheet, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { colors, radii, shadows, sheetSizes } from '@/ui/theme';
import { SheetHeader } from './SheetHeader';
import { useSheetRise } from './useSheetRise';

type Props = {
  /** Je list otevřený; zavřený list nic nekreslí. */
  visible: boolean;
  title: string;
  /** Zavření: tlačítko, ťuknutí do ztmavlého rozhovoru, systémové Zpět a gesto čtečky. */
  onClose: () => void;
  children?: ReactNode;
};

/**
 * Spodní list (návrh „Spodní list · hlavička“, Šuplík): vyjede přes rozhovor a rozhovor pod
 * ním ztmavne. Nahoře úchyt, nadpis 30 a zavření. Čtečka zůstane v listu, dokud je otevřený.
 */
export function BottomSheet({ visible, title, onClose, children }: Props) {
  if (!visible) return null;

  return (
    <Modal transparent visible animationType="none" statusBarTranslucent navigationBarTranslucent onRequestClose={onClose}>
      <OpenSheet title={title} onClose={onClose}>
        {children}
      </OpenSheet>
    </Modal>
  );
}

function OpenSheet({ title, onClose, children }: Omit<Props, 'visible'>) {
  const { translateY, scrimOpacity } = useSheetRise();
  const { bottom } = useSafeAreaInsets();

  return (
    <View style={styles.screen}>
      <Animated.View style={[styles.scrim, { opacity: scrimOpacity }]}>
        {/* Ztmavlý rozhovor zavře list ťuknutím; čtečka zavírá tlačítkem nebo gestem zpět. */}
        <Pressable accessible={false} accessibilityElementsHidden importantForAccessibility="no-hide-descendants" onPress={onClose} style={styles.fill} />
      </Animated.View>
      <Animated.View
        accessibilityViewIsModal
        onAccessibilityEscape={onClose}
        style={[styles.sheet, { paddingBottom: sheetSizes.paddingBottom + bottom, transform: [{ translateY }] }]}
      >
        <SheetHeader title={title} onClose={onClose} />
        {children}
      </Animated.View>
    </View>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, justifyContent: 'flex-end' },
  scrim: { ...StyleSheet.absoluteFill, backgroundColor: colors.fill.scrim },
  fill: { flex: 1 },
  sheet: {
    backgroundColor: colors.fill.paper,
    borderTopLeftRadius: radii.sheet,
    borderTopRightRadius: radii.sheet,
    boxShadow: [shadows.sheet],
    paddingTop: sheetSizes.paddingTop,
    paddingHorizontal: sheetSizes.paddingHorizontal,
    gap: sheetSizes.gap,
  },
});
