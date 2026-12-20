import { dateOf } from '@/time/calendar/calendarDates';
import type { RecordRow } from '../../records/recordSource';

/** Řádky jednoho měsíce: `month` je `YYYY-MM`, `null` u řádků bez data (jedna skupina bez nadpisu). */
export type MonthGroup = { readonly month: string | null; readonly rows: readonly RecordRow[] };

/**
 * Řádky seznamu rozdělené po měsících podle `date` řádku (čas ze serveru v pásmu firmy; měsíc je jeho začátek, nic se
 * nepřepočítává). Pořadí ze serveru zůstává: řádky téhož měsíce za sebou tvoří skupinu a další stránka bez nového
 * měsíce pokračuje v poslední skupině.
 */
export function monthGroups(rows: readonly RecordRow[]): readonly MonthGroup[] {
  return rows.reduce<MonthGroup[]>((groups, row) => {
    const month = row.date === null ? null : dateOf(row.date).slice(0, 7);
    const last = groups.at(-1);

    return last !== undefined && last.month === month ? [...groups.slice(0, -1), { month, rows: [...last.rows, row] }] : [...groups, { month, rows: [row] }];
  }, []);
}
