/** Datum a čas na hodinách v jednom pásmu: měsíc 1–12, den v týdnu v pořadí `Date.getDay()` (0 = neděle). */
export type ZonedDate = {
  readonly year: number;
  readonly month: number;
  readonly day: number;
  readonly hour: number;
  readonly minute: number;
  readonly weekday: number;
};

const formatters = new Map<string, Intl.DateTimeFormat | null>();

/**
 * Formátovač pásma, jeden na název (v seznamu zpráv se ptá každá bublina). Název, který telefon
 * nezná, vyhodí `RangeError`: pamatuje se `null` a čas se ukáže v pásmu telefonu.
 */
function formatterOf(timeZone: string): Intl.DateTimeFormat | null {
  const known = formatters.get(timeZone);
  if (known !== undefined) return known;
  let formatter: Intl.DateTimeFormat | null = null;
  try {
    formatter = new Intl.DateTimeFormat('en-US', { timeZone, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric' });
  } catch {
    formatter = null;
  }
  formatters.set(timeZone, formatter);

  return formatter;
}

const phoneDate = (at: Date): ZonedDate => ({ year: at.getFullYear(), month: at.getMonth() + 1, day: at.getDate(), hour: at.getHours(), minute: at.getMinutes(), weekday: at.getDay() });

/**
 * Co v okamžiku `at` ukazují hodiny a kalendář v pásmu `timeZone` (IANA název, #686); pravidla pásma
 * včetně změny času drží `Intl` telefonu (Hermes na iOS i Androidu `timeZone` a `formatToParts` umí).
 * Bez pásma (`null`), s názvem, který telefon nezná, když `Intl` nevrátí čísla, nebo když vrátí dopoledne/odpoledne
 * (telefon `hourCycle: 'h23'` nevzal, „15:20“ by se ukázalo jako „3:20“), platí pásmo telefonu.
 *
 * TODO(#280): den podpisu protokolu (`signed_at`, UTC) číst tudy, ne z prvních deseti znaků zápisu.
 */
export function zonedDate(at: Date, timeZone: string | null): ZonedDate {
  const formatter = timeZone === null ? null : formatterOf(timeZone);
  if (formatter === null) return phoneDate(at);
  const parts = new Map(formatter.formatToParts(at).map(({ type, value }) => [type, Number(value)]));
  const [year, month, day, hour, minute] = (['year', 'month', 'day', 'hour', 'minute'] as const).map((type) => parts.get(type) ?? Number.NaN);
  if (parts.has('dayPeriod') || [year, month, day, hour, minute].some((part) => !Number.isInteger(part))) return phoneDate(at);

  // Půlnoc některé verze ICU píšou jako 24; den v týdnu se počítá z data, ne z anglické zkratky.
  return { year, month, day, hour: hour % 24, minute, weekday: new Date(Date.UTC(year, month - 1, day)).getUTCDay() };
}

/** Pořadové číslo kalendářního dne: rozdíl dvou je počet dní mezi daty, i přes změnu času. */
export const dayNumber = ({ year, month, day }: ZonedDate): number => Date.UTC(year, month - 1, day) / (24 * 60 * 60 * 1000);
