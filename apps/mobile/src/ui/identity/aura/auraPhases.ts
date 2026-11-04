import type { AuraSkyName } from '../../theme';

/** Čas dne (místní čas uživatele): hodina 0–23 a minuta 0–59. */
export type TimeOfDay = { readonly hour: number; readonly minute: number };

/** Fáze aury: obloha z tokenů, slovo pro čtečku a příběh a minuta dne, kdy začíná. */
export type AuraPhase = { readonly sky: AuraSkyName; readonly word: string; readonly startsAt: number };

const at = (hour: number, minute = 0) => hour * 60 + minute;

/**
 * Fáze aury podle pruhu v návrhu 8c: východ 7:00, ráno 10:00, poledne 13:00, západ 17:30,
 * modrá hodina 19:30 a od 22:00 noc až do východu. Seřazené podle začátku; nová fáze je
 * nový záznam.
 */
export const auraPhases = [
  { sky: 'sunrise', word: 'východ', startsAt: at(7) },
  { sky: 'morning', word: 'ráno', startsAt: at(10) },
  { sky: 'noon', word: 'poledne', startsAt: at(13) },
  { sky: 'sunset', word: 'západ', startsAt: at(17, 30) },
  { sky: 'blueHour', word: 'modrá hodina', startsAt: at(19, 30) },
  { sky: 'night', word: 'noc', startsAt: at(22) },
] as const satisfies readonly AuraPhase[];

/**
 * Fáze aury v daný čas: poslední fáze, která už začala. Před východem trvá noc
 * z předchozího večera (poslední fáze dne).
 */
export function auraPhaseAt({ hour, minute }: TimeOfDay): AuraPhase {
  if (!Number.isInteger(hour) || !Number.isInteger(minute) || hour < 0 || hour > 23 || minute < 0 || minute > 59) {
    throw new RangeError(`Čas ${hour}:${minute} není čas dne.`);
  }
  const minuteOfDay = at(hour, minute);

  return auraPhases.findLast((phase) => phase.startsAt <= minuteOfDay) ?? auraPhases[auraPhases.length - 1];
}
