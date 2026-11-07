import { DateRow } from '../../../../../../ui/calendar/dateRow/DateRow';
import { customerOf, spokenWorkOf, workOf, type AppointmentPart } from '../../../../../blocks/calendar/appointmentParts';
import { appointmentSpan, calendarDay, clockSpan, dateOf, datedSpan, spokenAppointmentRange, spokenDate, spokenRange } from '../../../../../blocks/calendar/calendarDates';
import { dayTileOf } from '../../../../../blocks/calendar/dayTile';
import { proposalTexts } from '../../../../proposalTexts';

/** Termín, na který návrh odkazuje, a co řádek v kartě znamená; popisek patří k ID, ne k pozici. */
type AppointmentRef = { readonly id: string; readonly caption?: string };

/** Jiný čas, který návrh nabízí. */
type Alternative = { readonly starts_at: string; readonly ends_at: string };

/** API vrací ID malými písmeny, `payload` je nechává, jak přišla. */
const sameId = (one: string, other: string) => one.toLowerCase() === other.toLowerCase();

/** Termín s tímto ID; výpis má jednu položku na termín, od začátku první části do konce poslední. Mezitím smazaný ve výpisu není. */
export const appointmentOf = (appointments: readonly AppointmentPart[], id: string) => appointments.find(({ appointment_id }) => sameId(appointment_id, id));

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
    .flatMap(({ id, caption }) => {
      const part = appointmentOf(appointments, id);

      return part ? [appointmentRow(part, caption)] : [];
    });
}

/** Řádky jiných časů: popisek je vidět jen nad prvním, čtečka řekne roli u každého. Návrh dnešek neukazuje. */
export function alternativeRows(alternatives: readonly Alternative[]) {
  const { alternatives: role } = proposalTexts.appointmentCollision;

  return alternatives.map(({ starts_at: start, ends_at: end }, index) => {
    const day = calendarDay(dateOf(start));

    return (
      <DateRow
        key={start}
        {...dayTileOf(day, null)}
        spoken={[role, spokenDate(day), spokenRange(start, end)].join(', ')}
        caption={index === 0 ? role : undefined}
        title={datedSpan(start, clockSpan(start, end))}
      />
    );
  });
}
