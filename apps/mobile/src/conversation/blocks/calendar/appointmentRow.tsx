import { TimeSlot } from '@/ui/calendar/timeSlot/TimeSlot';
import type { BlockContext } from '@/conversation/blocks/blockModule';
import { appointmentPress, customerOf, lookOf, spokenWorkOf, workOf, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import { clockOf } from '@/time/calendar/calendarDates';

/**
 * Termín jako řádek dne: kdo a kde („Svoboda · Bubeneč“, celý text místa realizace), co, v barvě člověka s avatarem.
 * Sdílí ho denní blok (`regular`) i rozbalený den v týdnu a měsíci (#606, `compact`: nižší řádky podle návrhu); ťuknutí otevře detail termínu.
 */
export function appointmentRow(part: AppointmentPart, openDetail: BlockContext['openDetail'], density: 'regular' | 'compact' = 'regular') {
  const who = [customerOf(part), part.place].filter(Boolean);

  return (
    <TimeSlot
      key={`${part.appointment_id}:${part.start}`}
      start={clockOf(part.start)}
      end={clockOf(part.end)}
      title={who.join(' · ')}
      spokenTitle={who.join(', ')}
      detail={workOf(part)}
      spokenDetail={spokenWorkOf(part)}
      look={lookOf(part)}
      density={density}
      {...appointmentPress(openDetail, part)}
      person={part.person_id === undefined ? undefined : { id: part.person_id, initial: part.initial }}
    />
  );
}
