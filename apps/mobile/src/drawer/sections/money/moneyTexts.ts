import type { components } from '@remeslobot/contracts';
import { gendered, inGender, ungendered, type ByGender } from '@/text/byGender';
import { countForm } from '@/text/countForm';

/** Měsíc v šestém pádu po „v“ („v prosinci“); pořadí podle čísla měsíce. Tabulka slov, ne skloňování kódem. */
const monthsIn = ['lednu', 'únoru', 'březnu', 'dubnu', 'květnu', 'červnu', 'červenci', 'srpnu', 'září', 'říjnu', 'listopadu', 'prosinci'] as const;

/** Odkud Bára o platbě ví (`source` z kontraktu); původ, který aplikace nezná (novější server), slovo nemá. */
const sources: Readonly<Record<string, ByGender<string>>> = {
  manual: gendered('řekla jsi', 'řekl jsi'),
  bank: ungendered('z banky'),
};

/**
 * Texty přihrádky Peníze (#1526, návrh 10c): „Kdo dluží“ a „Naposledy zaplaceno“ jsou z návrhu, „řekl jsi“
 * místo „banka“ u platby z návrhu 31b (v rodě účtu, #992), „dluží 2 375“ z návrhu dlaždice nahradil počet
 * neuhrazených faktur, protože server na dlaždici posílá počet. Ostatní věty jsou volby agenta k #1526.
 */
export const moneyTexts = {
  loading: 'Načítám peníze',
  /** Dlaždice: počet otevřených faktur (rod podle „faktura“). */
  tile: (count: number) => countForm(count, { zero: 'nikdo nedluží', one: 'neuhrazená', few: 'neuhrazené', many: 'neuhrazených' }),
  month: {
    /** Měsíc ze serveru je `2026-12`; z čehokoli jiného zbude věta bez měsíce. */
    invoiced: (month: string) => {
      const name = monthsIn[Number(month.slice(5, 7)) - 1];

      return name === undefined ? 'Vyfakturováno tento měsíc' : `Vyfakturováno v ${name}`;
    },
    invoices: (count: number) => countForm(count, { zero: 'žádná faktura', one: 'faktura', few: 'faktury', many: 'faktur' }),
    paid: 'Zaplaceno',
    waiting: 'Čeká',
    overdue: 'Po splatnosti',
    costs: 'Náklady',
  },
  debtors: {
    title: 'Kdo dluží',
    none: 'Nikdo ti nedluží.',
    dueOn: (day: string) => `splatná ${day}`,
    daysOverdue: (days: number) => `${countForm(days, { zero: '0 dnů', one: 'den', few: 'dny', many: 'dnů' })} po splatnosti`,
    reminders: (count: number, lastDay: string | null) => `${countForm(count, { zero: 'bez připomínky', one: 'připomínka', few: 'připomínky', many: 'připomínek' })}${lastDay === null ? '' : `, poslední ${lastDay}`}`,
    ofTotal: (amount: string) => `z ${amount}`,
  },
  payments: {
    title: 'Naposledy zaplaceno',
    paid: (amount: string) => `+ ${amount}`,
    /** Datum a odkud o platbě Bára ví; bez původu jen datum. */
    line: (day: string, source: string | null) => (source === null ? day : `${day} · ${source}`),
    source: (source: string, gender: components['schemas']['AccountGender'] | null): string | null => {
      const words = sources[source];

      return words === undefined ? null : inGender(words, gender);
    },
  },
};
