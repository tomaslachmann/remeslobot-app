import { DateRow } from '../../../../../../ui/calendar/dateRow/DateRow';
import { customerOf, spokenWorkOf, workOf, type AppointmentPart } from '../../../../../blocks/calendar/appointmentParts';
import { appointmentSpan, calendarDay, dateOf, datedSpan, spokenAppointmentRange, spokenDate } from '../../../../../blocks/calendar/calendarDates';
import { dayTileOf } from '../../../../../blocks/calendar/dayTile';

/** Termín, na který návrh odkazuje, a co řádek v kartě znamená; popisek patří k ID, ne k pozici. */
export type AppointmentRef = { readonly id: string; readonly caption?: string };

/** API vrací ID malými písmeny, `payload` je nechává, jak přišla. */
const sameId = (one: string, other: string) => one.toLowerCase() === other.toLowerCase();

/** Kdo a kdy na jednom řádku (28a). Dlaždice čtečka nečte, datum řekne po jméně jako šedý popisek. Návrh dnešek neukazuje. */
function appointmentRow(part: AppointmentPart, caption?: string) {
  const day = calendarDay(dateOf(part.start));

  return (
    <DateRow
      key={part.appointment_id}
      {...dayTileOf(day, null)}
      spoken={[caption, customerOf(part), spokenWorkOf(part), spokenDate(day), spokenAppointmentRange(part.start, part.end)].filter(Boolean).join(', ')}
      caption={caption}
      title={[customerOf(part), workOf(part)].filter(Boolean).join(' · ')}
      detail={datedSpan(part.start, appointmentSpan(part.start, part.end))}
    />
  );
}

/**
 * Řádky termínů v pořadí `refs`, každý termín jednou (první odkaz vyhrává). Termín, který ve výpisu
 * není (mezitím smazaný), řádek nemá a nemá ani popisek: karta zůstane použitelná bez něj.
 */
export function appointmentRows(appointments: readonly AppointmentPart[], refs: readonly AppointmentRef[]) {
  return refs
    .filter(({ id }, index) => refs.findIndex((other) => sameId(other.id, id)) === index)
    .flatMap(({ id, caption }) => appointments.filter(({ appointment_id }) => sameId(appointment_id, id)).map((part) => appointmentRow(part, caption)));
}
