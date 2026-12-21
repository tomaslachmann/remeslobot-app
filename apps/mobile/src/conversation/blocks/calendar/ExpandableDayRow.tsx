import { useState } from 'react';
import { View } from 'react-native';
import { calendarDetailTexts } from '@/calendar/detail/calendarDetailTexts';
import { DateRow } from '@/ui/calendar/dateRow/DateRow';
import type { BlockContext } from '@/conversation/blocks/blockModule';
import { DayAppointments } from '@/conversation/blocks/calendar/DayAppointments';
import { labelledHeadlineOf, spokenHeadlineOf, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import { spokenDate, type CalendarDay } from '@/time/calendar/calendarDates';
import { dayTileOf } from '@/time/calendar/dayTile';

type Props = { day: CalendarDay; today: string; parts: readonly AppointmentPart[]; context: Pick<BlockContext, 'openDetail' | 'sendText' | 'busy'> };

/**
 * Řádek dne v týdnu, který má víc termínů (#606, návrh B): ťuknutí den rozbalí pod řádkem (termíny z dat bloku
 * a „Shrň mi den“), druhé ťuknutí ho sbalí. Rozbalení je místní stav řádku, po zavření detailu termínu je řemeslník
 * zpět u rozbaleného dne.
 */
export function ExpandableDayRow({ day, today, parts, context }: Props) {
  const [expanded, setExpanded] = useState(false);

  return (
    <View>
      <DateRow
        {...dayTileOf(day, today)}
        spoken={[spokenDate(day), ...parts.map(spokenHeadlineOf)].join(', ')}
        title={parts.map(labelledHeadlineOf).join(', ')}
        expanded={expanded}
        hint={expanded ? calendarDetailTexts.hints.dayExpanded : calendarDetailTexts.hints.dayCollapsed}
        onPress={() => setExpanded((open) => !open)}
      />
      {expanded ? <DayAppointments date={day.date} parts={parts} context={context} /> : null}
    </View>
  );
}
