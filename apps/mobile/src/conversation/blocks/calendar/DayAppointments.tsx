import { StyleSheet, Text, View } from 'react-native';
import { calendarDetailTexts } from '@/calendar/detail/calendarDetailTexts';
import { appointmentRow } from '@/conversation/blocks/calendar/appointmentRow';
import type { AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import type { BlockContext } from '@/conversation/blocks/blockModule';
import { Button } from '@/ui/controls/button/Button';
import { calendarDay, dayTitle, spokenDate } from '@/time/calendar/calendarDates';
import { colors, spacing, typography } from '@/ui/theme';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';

type Props = {
  /** Den (`YYYY-MM-DD`), jehož termíny se ukazují. */
  date: string;
  parts: readonly AppointmentPart[];
  context: Pick<BlockContext, 'openDetail' | 'sendText' | 'busy'>;
  /** Nadpis dne nad řádky (měsíc: seznam je pod mřížkou, ne pod řádkem dne); v týdnu ho řádek dne nahrazuje. */
  titled?: boolean;
};

/**
 * Rozbalený den (#606, návrh B): termíny dne z dat bloku jako řádky denního bloku (ťuknutí otevře detail
 * termínu) a tlačítko „Shrň mi den“, kterým si řemeslník řekne Báře o shrnutí (věta odejde jeho jménem
 * jako rychlá odpověď; když odejít nesmí, tlačítko je neaktivní). Bez serveru a bez tahu modelu, dokud
 * o shrnutí nepožádá.
 */
export function DayAppointments({ date, parts, context: { openDetail, sendText, busy }, titled = false }: Props) {
  const assistant = useAssistant();
  const day = calendarDay(date);
  const sorted = [...parts].sort((first, second) => Date.parse(first.start) - Date.parse(second.start));

  return (
    <View style={styles.day}>
      {titled ? (
        <Text accessibilityRole="header" style={styles.title}>
          {dayTitle(day)}
        </Text>
      ) : null}
      {sorted.map((part) => appointmentRow(part, openDetail, 'compact'))}
      <View style={styles.action}>
        <Button
          variant="outline"
          size="M"
          label={calendarDetailTexts.summarizeDay.label}
          accessibilityLabel={calendarDetailTexts.summarizeDay.spoken(spokenDate(day))}
          accessibilityHint={calendarDetailTexts.summarizeDay.hint(assistant)}
          disabled={busy}
          onPress={() => void sendText(calendarDetailTexts.summarizeDay.ask(spokenDate(day)))}
        />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  day: { paddingBottom: spacing.l, backgroundColor: colors.fill.surfaceSoft },
  title: { ...typography.calloutStrong, color: colors.text.ink, paddingHorizontal: spacing.l, paddingBottom: spacing.s },
  action: { paddingHorizontal: spacing.l, paddingTop: spacing.s },
});
