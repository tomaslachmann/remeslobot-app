import { clockFromTime } from '@/time/calendar/calendarDates';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { weekdaysFromMonday } from '@/time/weekdays';
import { settingsTexts as texts } from './settingsTexts';
import type { AccountSettings, NameForms } from './useAccountSettings';

/** Jeden údaj nastavení: popisek a hodnota. */
export type SettingsRow = { readonly key: string; readonly label: string; readonly value: string };

type Day = AccountSettings['working_hours']['effective'][number];

const rangesOf = ({ ranges }: Day) => ranges.map(({ from, to }) => `${clockFromTime(from)}–${clockFromTime(to)}`).join(texts.rangesJoin);

/**
 * Týden jako věta („po–čt 8:00–16:00, pá 8:00–12:00“): po sobě jdoucí dny se stejnou pracovní dobou se
 * spojí do rozsahu. Den bez úseků API neposílá; týden bez pracovní doby je `null`.
 */
export function weekLine(days: readonly Day[]): string | null {
  const groups: { from: number; to: number; time: string }[] = [];
  for (const day of [...days].filter(({ ranges }) => ranges.length > 0).sort((a, b) => a.day - b.day)) {
    const time = rangesOf(day);
    const last = groups[groups.length - 1];
    if (last !== undefined && last.time === time && last.to === day.day - 1) last.to = day.day;
    else groups.push({ from: day.day, to: day.day, time });
  }
  const name = (day: number) => weekdaysFromMonday[day - 1] ?? String(day);

  return groups.length === 0 ? null : groups.map(({ from, to, time }) => `${from === to ? name(from) : `${name(from)}–${name(to)}`} ${time}`).join(', ');
}

/**
 * Údaje nastavení v pořadí z ticketu: jméno a hlas parťáka, oslovení, tvary jména, pracovní doba, obor, region,
 * výchozí místo.
 * Údaj, který člověk zatím neřekl, řádek má a říká „Zatím neřečeno“. Oslovení, které aplikace nezná
 * (novější server), a tvary jména, které se nenačetly (`nameForms` je `undefined`), řádek nemají.
 */
export function settingsRows(settings: AccountSettings, nameForms: NameForms | null | undefined, assistant: Assistant): SettingsRow[] {
  const cases = nameForms?.name_forms ?? null;
  const forms = cases === null ? null : [cases.genitive, cases.dative, cases.accusative, cases.instrumental].join(', ');
  const rows: [string, string, string | null | undefined][] = [
    ['assistant', texts.fields.assistant, `${assistant.name}, ${texts.voice(assistant)}`],
    ['address', texts.fields.address, Object.hasOwn(texts.addresses, settings.address) ? texts.addresses[settings.address] : undefined],
    ['salutation', texts.fields.salutation, settings.salutation],
    ['nameForms', texts.fields.nameForms, nameForms === undefined ? undefined : forms],
    ['workingHours', texts.fields.workingHours, weekLine(settings.working_hours.effective)],
    ['trade', texts.fields.trade, settings.trade],
    ['region', texts.fields.region, settings.region],
    ['homeBase', texts.fields.homeBase, settings.home_base?.address ?? null],
  ];

  return rows.flatMap(([key, label, value]) => (value === undefined ? [] : [{ key, label, value: value === null || value === '' ? texts.unset : value }]));
}
