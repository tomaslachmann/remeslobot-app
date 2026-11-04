import type { ReactNode } from 'react';
import { Pressable, StyleSheet, Text, View, type StyleProp, type TextStyle } from 'react-native';
import { Icon } from '../../../icon/Icon';
import type { IconName } from '../../../icon/icons';
import { colors, drawerSizes, minimumTouchTarget, spacing, typography, type TextColor } from '../../../theme';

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
  return (
    <View style={styles.row}>
      <Pressable accessible accessibilityRole="link" accessibilityLabel={`${time}, ${step}, ${origin}`} onPress={onOpen} style={styles.open}>
        <Text style={styles.time}>{time}</Text>
        <View style={styles.texts}>
          <Text style={[styles.step, stepStyle]}>{step}</Text>
          <Text style={styles.origin}>{origin}</Text>
        </View>
        <Icon name={icon} size={drawerSizes.logIconSize} tint={tint} />
      </Pressable>
      {after}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingHorizontal: spacing.l },
  open: { flex: 1, minHeight: minimumTouchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingVertical: spacing.m },
  time: { ...typography.footnote, minWidth: drawerSizes.logTimeWidth, color: colors.text.gray },
  texts: { flex: 1 },
  step: { ...typography.subheadStrong, color: colors.text.ink },
  origin: { ...typography.origin, color: colors.text.gray },
});
