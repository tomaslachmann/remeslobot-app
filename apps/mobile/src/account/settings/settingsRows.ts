import { weekdaysFromMonday } from '@/time/weekdays';
import { settingsTexts as texts } from './settingsTexts';
import type { AccountSettings, NameForms } from './useAccountSettings';

/** Jeden údaj nastavení: popisek a hodnota. */
export type SettingsRow = { readonly key: string; readonly label: string; readonly value: string };

type Day = AccountSettings['working_hours']['effective'][number];

/** Hodina bez nuly na začátku („08:00“ je „8:00“), jak se píše jinde v aplikaci. */
const clock = (time: string) => `${Number(time.slice(0, 2))}${time.slice(2, 5)}`;

const rangesOf = ({ ranges }: Day) => ranges.map(({ from, to }) => `${clock(from)}–${clock(to)}`).join(texts.rangesJoin);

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
 * Údaje nastavení v pořadí z ticketu: oslovení, tvary jména, pracovní doba, obor, region, výchozí místo.
 * Údaj, který člověk zatím neřekl, řádek má a říká „Zatím neřečeno“.
 * TODO(#457): jméno a hlas parťáka (API je zatím neposílá).
 */
export function settingsRows(settings: AccountSettings, nameForms: NameForms | null): SettingsRow[] {
  const cases = nameForms?.name_forms ?? null;
  const forms = nameForms?.short_name == null || cases === null ? null : [nameForms.short_name, cases.genitive, cases.dative, cases.accusative, cases.instrumental].join(', ');
  const rows: [string, string, string | null][] = [
    ['address', texts.fields.address, texts.addresses[settings.address] ?? null],
    ['salutation', texts.fields.salutation, settings.salutation],
    ['nameForms', texts.fields.nameForms, forms],
    ['workingHours', texts.fields.workingHours, weekLine(settings.working_hours.effective)],
    ['trade', texts.fields.trade, settings.trade],
    ['region', texts.fields.region, settings.region],
    ['homeBase', texts.fields.homeBase, settings.home_base?.address ?? null],
  ];

  return rows.map(([key, label, value]) => ({ key, label, value: value === null || value === '' ? texts.unset : value }));
}
