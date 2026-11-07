import { shortName } from '../../../../people/names/personNames';
import { DateRow } from '../../../../ui/calendar/dateRow/DateRow';
import type { BlockModule } from '../../blockModule';
import { blockTexts } from '../../blockTexts';
import { calendarDay, clockOf, dateOf, monthShortYear, spokenDate } from '../../calendar/calendarDates';

/**
 * Návštěvy u zákazníka (návrh 7f, „Kdy jsem byl u Malého?“): zákazník a počet návštěv, pod
 * tím návštěvy od nejnovější s datem, zakázkou, druhem a časem. Zákazník krátkým jménem,
 * bez něj celým (#484).
 */
export const visitsBlock: BlockModule<'visits'> = ({ customer, customer_short, visits }) => {
  const header = { icon: 'users', title: `${shortName({ name: customer, short_name: customer_short ?? null, identifier: null })} · ${blockTexts.visits(visits.length)}` } as const;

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
              spokenDate={spokenDate(day)}
              title={part.job}
              detail={[blockTexts.kinds[part.kind], `${clockOf(part.start)}–${clockOf(part.end)}`].filter(Boolean).join(' · ')}
            />
          );
        }),
      };
};
