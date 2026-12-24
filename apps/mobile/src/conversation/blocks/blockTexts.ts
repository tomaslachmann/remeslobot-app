import { gendered } from '@/text/byGender';
import { countForm } from '@/text/countForm';
import { decimalComma } from '@/text/decimalComma';
import { inAssistantGender, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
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

/** Co okno volna ukáže: titulek z hodin („Od 11:00“) a pod ním rozmezí, nebo co zbytek dne zabírá. */
type WindowText = {
  readonly title: (start: string, end: string, range: string) => string;
  /** Popisek z rozmezí a termínů dne („Kučerová 8:00 · návrh“); `null`, když den nic jiného nemá. */
  readonly detail: (range: string, appointments: string | null) => string | undefined;
};

/** Okno volna podle toho, jakou část pracovního dne zabírá (návrh 7f): celý den s rozmezím, jinak od kdy, do kdy, nebo rozmezí, a pod tím termíny dne. */
const windowTexts: Readonly<Record<WindowExtent, WindowText>> = {
  whole_day: { title: () => 'Celý den', detail: (range) => range },
  until_end: { title: (start) => `Od ${start}`, detail: (range, appointments) => appointments ?? range },
  from_start: { title: (_start, end) => `Do ${end}`, detail: (range, appointments) => appointments ?? range },
  part: { title: (_start, _end, range) => range, detail: (_range, appointments) => appointments ?? undefined },
};

/** Části kalendáře, o kterých Bára zatím neví (`unknown` v bloku volna, #79, #80). */
const unknownSources: Readonly<Record<UnknownSource, string>> = { busy_time: 'o tvých soukromých věcech', absence: 'o tom, kdy nejsi v práci' };

/** Novější server může poslat zdroj, který tahle verze aplikace nezná: technický klíč se neukáže. */
const isNamedSource = (source: string) => Object.hasOwn(unknownSources, source);

/** „Co jsem se naučila“ v rodě parťáka (#457). */
const learned = gendered('naučila', 'naučil');

/** Texty bloků kalendáře a návštěv v rozhovoru na jednom místě (návrh 7f). */
export const blockTexts = {
  emptyDay: 'Nic v kalendáři',
  /** Hlavička karty dokumentu (#2286). */
  paper: 'Dokument',
  /** Odkud den je, vpravo v hlavičce (návrh 7f). */
  fromCalendar: 'z kalendáře',
  /** Mezera mezi termíny dne („Volno do večera“, „Volno do 12:00“); starší blok bez `extent` řekne do kdy. */
  freeUntil: (extent: WindowExtent | undefined, end: string) => freeUntil[extent ?? 'part'](end),
  /** Okno volna („Celý den“, „Od 11:00“, „Do 14:00“); starší blok bez `extent` jen rozmezím. */
  window: (extent: WindowExtent | undefined): WindowText => windowTexts[extent ?? 'part'],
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
  /** Odkud návštěvy jsou, za počtem (návrh 7f, „2 návštěvy · ze šuplíku“). */
  fromDrawer: 'ze šuplíku',
  openInDrawer: 'Otevřít v šuplíku',
  /** Délka návštěvy z časů v hodinách na desetiny („2,5 h“). */
  hours: (minutes: number) => `${decimalComma(Math.round(minutes / 6) / 10)} h`,
  /** Týdenní shrnutí (#286): nadpis, pod ním věty pamětí beze změny, a odkaz do Dohod. */
  learnedWeek: {
    title: (assistant: Assistant) => `Tento týden jsem se ${inAssistantGender(learned, assistant)}`,
    agreementFromProposal: 'Z mého návrhu',
    inAgreements: (assistant: Assistant) => `Všechno, co jsem se ${inAssistantGender(learned, assistant)}, je v Dohodách`,
  },
  /** Nabídka dvojic jméno a hlas (#1649). */
  assistantPairs: {
    title: 'Vyber si jméno a hlas',
    /** Věta Báře po ťuknutí na dvojici; jméno se neskloňuje (tvary jmen jsou na serveru, #457). */
    choose: (name: string, voice: string) => `Vybírám dvojici ${name}, ${voice}.`,
    chooseHint: 'Vybere tuhle dvojici jméno a hlas',
    chosen: 'Zvoleno',
    play: 'Ukázka',
    stop: 'Zastavit',
    playLabel: (name: string) => `Přehrát ukázku hlasu: ${name}`,
    stopLabel: (name: string) => `Zastavit ukázku hlasu: ${name}`,
  },
  /** Druh termínu (`kind`) slovem. */
  kinds: { survey: 'zaměření', work: 'práce' } as Record<string, string>,
  /** Co řekne čtečka, když Bára pošle kartu bez věty. */
  arrived: (assistant: Assistant) => ({
    schedule_day: 'Tady máš ten den v kalendáři.',
    schedule_week: 'Tady máš ten týden v kalendáři.',
    schedule_month: 'Tady máš ten měsíc v kalendáři.',
    free_time: 'Tady máš volná okna v kalendáři.',
    visits: 'Tady máš návštěvy u zákazníka.',
    learned_week: `Tady máš, co jsem se tento týden ${inAssistantGender(learned, assistant)}.`,
    assistant_pairs: 'Tady máš čtyři dvojice jméno a hlas.',
    handover_protocol: 'Tady máš předávací protokol.',
    paper: 'Tady máš dokument.',
  } satisfies { readonly [Type in BlockType]: string }),
};
