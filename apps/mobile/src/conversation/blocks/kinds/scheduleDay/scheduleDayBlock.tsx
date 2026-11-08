import { TimeSlot } from '@/ui/calendar/timeSlot/TimeSlot';
import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { customerOf, lookOf, spokenWorkOf, workOf } from '@/conversation/blocks/calendar/appointmentParts';
import { calendarDay, clockOf, dayTitle } from '@/conversation/blocks/calendar/calendarDates';

/**
 * Den (návrh 7f, „Co mám zítra?“): nadpis dne a termíny v pořadí začátku; prázdný den to řekne.
 * TODO(#602): barvy lidí, lokalita, avatar s iniciálou, mezery („Volno do večera“), „z kalendáře“.
 * TODO(#602): ikonu v hlavičce návrh nemá; rozhodnout, jestli zůstane.
 */
export const scheduleDayBlock: BlockModule<'schedule_day'> = ({ date, appointments }) => {
  const header = { icon: 'calendar', title: dayTitle(calendarDay(date)) } as const;

  return appointments.length === 0
    ? { header, text: { body: blockTexts.emptyDay } }
    : {
        header,
        rows: appointments.map((part) => (
          <TimeSlot
            key={`${part.appointment_id}:${part.start}`}
            start={clockOf(part.start)}
            end={clockOf(part.end)}
            title={customerOf(part)}
            detail={workOf(part)}
            spokenDetail={spokenWorkOf(part)}
            look={lookOf(part)}
          />
        )),
      };
};
