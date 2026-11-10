import { dateOf } from '@/conversation/blocks/calendar/calendarDates';
import type { RecordKindModule } from '../../../records/kinds/recordKind';
import { dayHref } from '../dayHref';

/**
 * Záznam návštěvy (druh `visits`): řádek ve výsledku hledání vede na detail dne, kdy návštěva
 * začala (`date` je začátek v pásmu firmy). Vícedenní návštěva se otevře na prvním dni. Návštěva
 * bez data nemá kam vést.
 */
export const visitRecordKind: RecordKindModule = {
  kind: 'visits',
  detailHref: (companyId, { date }) => (date === null ? undefined : dayHref(companyId, dateOf(date))),
};
