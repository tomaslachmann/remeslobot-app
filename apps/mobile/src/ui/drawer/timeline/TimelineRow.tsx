import { StyleSheet, Text, View } from 'react-native';
import { colors, minimumTouchTarget, radii, spacing, typography } from '@/ui/theme';

/** Čí je položka osy dne: zastávka řemeslníka je tmavá, krok Báry světlý (návrh 25a). */
export type TimelineTone = 'stop' | 'step';

type Props = {
  tone: TimelineTone;
  /** Čas v pásmu firmy („8:00“); položka bez času ho nemá. */
  time: string | null;
  title: string;
  /** Řádek pod názvem (zákazník a adresa zastávky). */
  note?: string | null;
};

/**
 * Položka osy dne (návrh 25a): čas vlevo, název a poznámka v kartě. Zastávky řemeslníka jsou tmavé,
 * protože to je jeho práce, Bářiny kroky světlé. Čtečka přečte čas, název a poznámku jedním
 * celkem; barva nic nenese sama, rozdíl říká i popisek kroku („Bára udělala“).
 */
export function TimelineRow({ tone, time, title, note = null }: Props) {
  const look = tones[tone];
  const label = [time, title, note].filter((part) => part !== null).join(', ');

  return (
    <View accessible accessibilityLabel={label} style={styles.row}>
      <Text style={styles.time}>{time ?? ''}</Text>
      <View style={[styles.card, look.card]}>
        <Text style={[styles.title, look.title]}>{title}</Text>
        {note === null ? null : <Text style={[styles.note, look.note]}>{note}</Text>}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'flex-start', gap: spacing.ml },
  time: { ...typography.footnote, color: colors.text.gray, width: spacing.xxl * 2 },
  card: { flex: 1, minHeight: minimumTouchTarget, borderRadius: radii.field, paddingVertical: spacing.m, paddingHorizontal: spacing.l, gap: spacing.xxs, justifyContent: 'center' },
  title: { ...typography.calloutStrong },
  note: { ...typography.footnote },
  stopCard: { backgroundColor: colors.fill.ink },
  stopTitle: { color: colors.text.onInk },
  stopNote: { color: colors.text.onInkSoft },
  stepCard: { backgroundColor: colors.fill.surface },
  stepTitle: { color: colors.text.ink },
  stepNote: { color: colors.text.gray },
});

/** Podoba podle toho, čí položka je; ke každé patří barva názvu a poznámky, aby kontrast držel na obou plochách. */
const tones = {
  stop: { card: styles.stopCard, title: styles.stopTitle, note: styles.stopNote },
  step: { card: styles.stepCard, title: styles.stepTitle, note: styles.stepNote },
} as const satisfies Record<TimelineTone, object>;
