import { DateRow } from '../../../../../../ui/calendar/dateRow/DateRow';
import { customerOf, spokenWorkOf, workOf } from '../../../../../blocks/calendar/appointmentParts';
import { calendarDay, clockSpan, dateOf, shortDate, spokenDate, spokenRange, weekdayShort } from '../../../../../blocks/calendar/calendarDates';
import { dayTileOf } from '../../../../../blocks/calendar/dayTile';
import type { OpenProposal } from '../../../../proposalModule';

/** Termín, na který návrh odkazuje; tvar je stejný jako v bloku kalendáře (`ScheduleSlots`). */
export type ProposalAppointment = OpenProposal['appointments'][number];

/** Kdo a kdy na jednom řádku (28a). Dlaždice čtečka nečte, datum řekne po jméně jako šedý popisek. */
function appointmentRow(part: ProposalAppointment) {
  const day = calendarDay(dateOf(part.start));

  return (
    <DateRow
      key={part.appointment_id}
      {...dayTileOf(day)}
      spoken={[customerOf(part), spokenWorkOf(part), spokenDate(day), spokenRange(part.start, part.end)].filter(Boolean).join(', ')}
      title={[customerOf(part), workOf(part)].filter(Boolean).join(' · ')}
      detail={`${weekdayShort(day)} ${shortDate(day)} · ${clockSpan(part.start, part.end)}`}
    />
  );
}

/**
 * Řádky termínů podle ID z návrhu, v pořadí `ids`. Termín, který ve výpisu není (mezitím smazaný),
 * řádek nemá: karta zůstane použitelná bez něj.
 */
export function appointmentRows(appointments: readonly ProposalAppointment[], ids: readonly string[]) {
  return ids.flatMap((id) => appointments.filter(({ appointment_id }) => appointment_id === id).map(appointmentRow));
}
