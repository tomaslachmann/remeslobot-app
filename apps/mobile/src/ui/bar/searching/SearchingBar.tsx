import { StyleSheet, Text, View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { askFieldLooks } from '@/ui/bar/field/askFieldLooks';
import { frameStyle } from '@/ui/controls/frame/frameStyle';
import { Orb } from '@/ui/identity/orb/Orb';
import { barSizes, colors, radii, spacing } from '@/ui/theme';

type Props = {
  /** Co Bára o hledání právě říká („Hledám v Dokladech…“); celou větu dodá volající. */
  status: string;
};

const look = askFieldLooks.resting;

/**
 * Lišta, když Bára hledá (návrh 12a „Bára hledá“): na místě pole je malá koule, která se hýbe,
 * a věta, kde Bára zrovna hledá. Psát do ní nejde, dokud Bára neodpoví. Čtečka větu ohlásí,
 * jakmile se objeví, a znovu, když se změní; koule nezazní zvlášť. S velkým písmem se věta
 * nezkracuje, lišta roste do výšky.
 *
 * TODO(#924): vpravo křížek 52, který hledání zruší (návrh 12a); zrušení dodá API.
 */
export function SearchingBar({ status }: Props) {
  useAnnouncement(status);

  return (
    <View style={[styles.field, frameStyle(look, { start: barSizes.orbPaddingStart, end: look.paddingEnd })]}>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <Orb size="bar" state="thinking" />
      </View>
      <Text style={[styles.status, look.font]}>{status}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  field: { minHeight: barSizes.height, borderRadius: radii.pill, flexDirection: 'row', alignItems: 'center', gap: barSizes.gap, paddingVertical: spacing.s },
  status: { flex: 1, minWidth: 0, color: colors.text.inkSoft },
});
