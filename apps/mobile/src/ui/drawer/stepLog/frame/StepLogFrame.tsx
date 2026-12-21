import type { ReactNode } from 'react';
import { Pressable, StyleSheet, Text, View, type StyleProp, type TextStyle } from 'react-native';
import { useLargeText } from '@/ui/accessibility/useLargeText';
import { Icon } from '@/ui/icon/Icon';
import type { IconName } from '@/ui/icon/icons';
import { colors, drawerSizes, minimumTouchTarget, spacing, typography, type TextColor } from '@/ui/theme';

type Props = {
  time: string;
  step: string;
  /** Druhý řádek: odkud krok je („schválil jsi ty“, „zahodila, nesedí s pravidly“). */
  origin: string;
  icon: IconName;
  /** Barva ikony vpravo. */
  tint: TextColor;
  /** Vzhled kroku podle podoby (zahozený je přeškrtnutý). */
  stepStyle?: StyleProp<TextStyle>;
  onOpen: () => void;
  /** Co stojí za odkazem (tlačítko „Vrátit“). */
  after?: ReactNode;
};

/**
 * Společný rám řádku deníku (obrazovka 11h): čas 13, krok tučně, pod ním původ a ikona vpravo.
 * Ťuknutí vede zpět do rozhovoru; čtečka přečte čas, krok i původ jako jeden odkaz.
 */
export function StepLogFrame({ time, step, origin, icon, tint, stepStyle, onOpen, after }: Props) {
  // Při velkém písmu je sloupec s krokem vedle času, ikony a tlačítka tak úzký, že se text láme po písmenech: tlačítko jde pod řádek
  // a čas nad krok, takže název se láme po slovech v celé šířce vedle ikony.
  const stacked = useLargeText();

  return (
    <View style={[styles.row, stacked && styles.stacked]}>
      <Pressable accessible accessibilityRole="link" accessibilityLabel={`${time}, ${step}, ${origin}`} onPress={onOpen} style={[styles.open, stacked && styles.openStacked]}>
        <Text style={styles.time}>{time}</Text>
        <View style={styles.body}>
          <View style={styles.texts}>
            <Text style={[styles.step, stepStyle]}>{step}</Text>
            <Text style={styles.origin}>{origin}</Text>
          </View>
          <Icon name={icon} size={drawerSizes.logIconSize} tint={tint} />
        </View>
      </Pressable>
      {after}
    </View>
  );
}

const styles = StyleSheet.create({
  openStacked: { flex: 0, alignSelf: 'stretch', flexDirection: 'column', alignItems: 'stretch', gap: 0, paddingVertical: spacing.s },
  stacked: { flexDirection: 'column', alignItems: 'flex-start', gap: 0 },
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingHorizontal: spacing.l },
  open: { flex: 1, minHeight: minimumTouchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingVertical: spacing.m },
  time: { ...typography.footnote, minWidth: drawerSizes.logTimeWidth, color: colors.text.gray },
  body: { flex: 1, flexDirection: 'row', alignItems: 'center', gap: spacing.m },
  texts: { flex: 1, minWidth: 0 },
  step: { ...typography.itemTitle, color: colors.text.ink },
  origin: { ...typography.note, color: colors.text.gray },
});
