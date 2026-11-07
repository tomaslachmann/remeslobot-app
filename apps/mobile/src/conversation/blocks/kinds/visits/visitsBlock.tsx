import { DateRow } from '../../../../ui/calendar/dateRow/DateRow';
import type { BlockModule } from '../../blockModule';
import { blockTexts } from '../../blockTexts';
import { customerOf, spokenWorkOf } from '../../calendar/appointmentParts';
import { calendarDay, clockRange, dateOf, monthShortYear, spokenDate, spokenRange } from '../../calendar/calendarDates';

/**
 * Server pošle nejvýš tolik návštěv (`VisitsTool::VISITS`): od tohoto počtu by číslo mohlo lhát.
 * TODO(#602): skutečný celkový počet ze serveru.
 */
const VISITS_LIMIT = 20;

/** Hlavička: zákazník a počet; bez návštěv jen zákazník, to řekne věta pod ním. */
function titleOf(customer: string, count: number): string {
  if (count === 0) return customer;

  return `${customer} · ${count >= VISITS_LIMIT ? blockTexts.latestVisits : blockTexts.visits(count)}`;
}

/**
 * Návštěvy u zákazníka (návrh 7f, „Kdy jsem byl u Malého?“): zákazník a počet návštěv, pod
 * tím návštěvy od nejnovější s datem, zakázkou, druhem a časem. Zákazník krátkým jménem,
 * bez něj celým (#484).
 * TODO(#602): délka, částka a zaplaceno; avatar zákazníka a „ze šuplíku“ místo ikony v hlavičce.
 */
export const visitsBlock: BlockModule<'visits'> = ({ customer, customer_short, visits }) => {
  const header = { icon: 'users', title: titleOf(customerOf({ customer, customer_short }), visits.length) } as const;

  return visits.length === 0
    ? { header, text: { body: blockTexts.noVisits } }
    : {
        header,
        rows: visits.map((part) => {
          const day = calendarDay(dateOf(part.start));

          return (
            <DateRow
              key={`${part.appointment_id}:${part.start}`}
              when="earlier"
              tile={{ label: monthShortYear(day), number: String(day.day), order: 'numberFirst' }}
              spoken={[spokenDate(day), spokenWorkOf(part), spokenRange(part.start, part.end)].join(', ')}
              title={part.job}
              detail={[blockTexts.kinds[part.kind], clockRange(part.start, part.end)].filter(Boolean).join(' · ')}
            />
          );
        }),
      };
};
