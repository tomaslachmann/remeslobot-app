import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Button } from '../../controls/button/Button';
import { Icon } from '../../icon/Icon';
import type { IconName } from '../../icon/icons';
import { colors, drawerSizes, minimumTouchTarget, spacing, typography } from '../../theme';

type Props = {
  /** Čas kroku („15:12“). */
  time: string;
  /** Ikona druhu kroku (e-mail, doklad, přečteno). */
  icon: IconName;
  /** Co Bára udělala („Odeslán e-mail Svobodovi“). */
  step: string;
  /** Odkaz zpět do rozhovoru, kde se krok stal. */
  onOpen: () => void;
  /**
   * Vrátit krok. Jen u toho, co ještě nedošlo k zákazníkovi; o tom rozhoduje volající, řádek
   * jen ukáže „Vrátit“, když tu funkci dostane.
   */
  onUndo?: () => void;
};

/**
 * Řádek deníku (návrh „Řádek deníku“, `CONTEXT.md` Deník): čas, ikona, krok a u vratného
 * kroku „Vrátit“. Ťuknutí na řádek vede zpět do rozhovoru; „Vrátit“ je samostatné tlačítko,
 * aby se k němu čtečka dostala i vedle odkazu.
 */
export function StepLogRow({ time, icon, step, onOpen, onUndo }: Props) {
  return (
    <View style={styles.row}>
      <Pressable accessible accessibilityRole="link" accessibilityLabel={`${time}, ${step}`} onPress={onOpen} style={styles.open}>
        <Text style={styles.time}>{time}</Text>
        <Icon name={icon} size={drawerSizes.logIconSize} tint={colors.text.ink} />
        <Text style={styles.step}>{step}</Text>
      </Pressable>
      {onUndo ? <Button label="Vrátit" variant="link" size="S" onPress={onUndo} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingHorizontal: spacing.l },
  open: { flex: 1, minHeight: minimumTouchTarget, flexDirection: 'row', alignItems: 'center', gap: spacing.m, paddingVertical: spacing.m },
  time: { ...typography.caption, minWidth: drawerSizes.logTimeWidth, color: colors.text.gray },
  step: { ...typography.subhead, flex: 1, color: colors.text.ink },
});
