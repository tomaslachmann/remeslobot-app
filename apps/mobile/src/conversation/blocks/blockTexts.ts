import { countForm } from '@/text/countForm';
import type { BlockSlots, BlockType } from './blockModule';

type UnknownSource = BlockSlots<'free_time'>['unknown'][number];

/** Jakou část pracovního dne volné okno zabírá; server ho počítá z pracovní doby (#602). */
export type WindowExtent = NonNullable<BlockSlots<'free_time'>['windows'][number]['extent']>;

/** Mezera dne podle toho, kde končí: do konce pracovní doby „do večera“, jinak do kdy (návrh 7f). */
const freeUntil: Readonly<Record<WindowExtent, (end: string) => string>> = {
  whole_day: () => 'Volno do večera',
  until_end: () => 'Volno do večera',
  from_start: (end) => `Volno do ${end}`,
  part: (end) => `Volno do ${end}`,
};

/** Části kalendáře, o kterých Bára zatím neví (`unknown` v bloku volna, #79, #80). */
const unknownSources: Readonly<Record<UnknownSource, string>> = { busy_time: 'o tvých soukromých věcech', absence: 'o tom, kdy nejsi v práci' };

/** Novější server může poslat zdroj, který tahle verze aplikace nezná: technický klíč se neukáže. */
const isNamedSource = (source: string) => Object.hasOwn(unknownSources, source);

/** Texty bloků kalendáře a návštěv v rozhovoru na jednom místě (návrh 7f). */
export const blockTexts = {
  emptyDay: 'Nic v kalendáři',
  /** Odkud den je, vpravo v hlavičce (návrh 7f). */
  fromCalendar: 'z kalendáře',
  /** Mezera mezi termíny dne („Volno do večera“, „Volno do 12:00“); starší blok bez `extent` řekne do kdy. */
  freeUntil: (extent: WindowExtent | undefined, end: string) => freeUntil[extent ?? 'part'](end),
  emptyWeek: 'Celý týden nic v kalendáři',
  emptyMonth: 'Celý měsíc nic v kalendáři',
  /** Den měsíce bez termínů pro čtečku: neznámé není volné, proto ne „volno“. */
  emptyMonthDay: 'nic v kalendáři',
  monthNote: 'Plná kolečka jsou potvrzené zakázky, obrys je návrh.',
  noWindows: 'Žádné volné okno',
  unknown: (sources: readonly UnknownSource[]) =>
    sources.every(isNamedSource) ? `Nevím ${sources.map((source) => unknownSources[source]).join(' a ')}, tak si to ještě ověř.` : 'Nevím o všem, co máš v plánu, tak si to ještě ověř.',
  /** Počet návštěv („1 návštěva“, „2 návštěvy“, „5 návštěv“). */
  visits: (count: number) => countForm(count, { zero: '0 návštěv', one: 'návštěva', few: 'návštěvy', many: 'návštěv' }),
  latestVisits: 'poslední návštěvy',
  noVisits: 'Zatím žádná návštěva',
  /** Týdenní shrnutí (#286): nadpis, pod ním věty pamětí beze změny, a odkaz do Dohod. */
  learnedWeek: { title: 'Tento týden jsem se naučila', inAgreements: 'Všechno, co jsem se naučila, je v Dohodách' },
  /** Druh termínu (`kind`) slovem. */
  kinds: { survey: 'zaměření', work: 'práce' } as Record<string, string>,
  /** Co řekne čtečka, když Bára pošle kartu bez věty. */
  arrived: {
    schedule_day: 'Tady máš ten den v kalendáři.',
    schedule_week: 'Tady máš ten týden v kalendáři.',
    schedule_month: 'Tady máš ten měsíc v kalendáři.',
    free_time: 'Tady máš volná okna v kalendáři.',
    visits: 'Tady máš návštěvy u zákazníka.',
    learned_week: 'Tady máš, co jsem se tento týden naučila.',
  } satisfies { readonly [Type in BlockType]: string },
};
