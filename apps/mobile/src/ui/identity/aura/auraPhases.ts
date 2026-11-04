import type { AuraSkyName } from '../../theme';
import type { SunTimes } from './sun/sunTimes';

/** Bod dne, ve kterém má aura čistou oblohu jedné fáze; mezi body se oblohy prolínají. */
export type AuraPhase = { readonly sky: AuraSkyName; readonly word: string; readonly at: (sun: SunTimes) => number };

const hour = 3_600_000;

/** Okamžik v podílu světlého dne (0 = východ, 1 = západ). */
const daylight = (sun: SunTimes, share: number) => sun.sunrise + (sun.sunset - sun.sunrise) * share;

/**
 * Fáze dne podle skutečného slunce (návrh 8c). Pruh 8c kreslí den s východem v 7:00 a
 * západem v 17:30: noc 5:00, východ 7:00, ráno 10:00, poledne 13:00, západ 17:30, modrá
 * hodina 19:30, noc 22:00. Body jsou proto vztažené ke slunci tak, aby ten den vyšly přesně
 * takhle: noc 2 h před východem, ráno a poledne ve 3/10,5 a 6/10,5 světlého dne, modrá
 * hodina 2 h a noc 4,5 h po západu. V zimě tak modrá hodina začne dřív, v létě později.
 * Seřazené podle času; nová fáze je nový záznam.
 */
export const auraPhases = [
  { sky: 'night', word: 'noc', at: (sun) => sun.sunrise - 2 * hour },
  { sky: 'sunrise', word: 'východ', at: (sun) => sun.sunrise },
  { sky: 'morning', word: 'ráno', at: (sun) => daylight(sun, 3 / 10.5) },
  { sky: 'noon', word: 'poledne', at: (sun) => daylight(sun, 6 / 10.5) },
  { sky: 'sunset', word: 'západ', at: (sun) => sun.sunset },
  { sky: 'blueHour', word: 'modrá hodina', at: (sun) => sun.sunset + 2 * hour },
  { sky: 'night', word: 'noc', at: (sun) => sun.sunset + 4.5 * hour },
] as const satisfies readonly AuraPhase[];

/** Aura v okamžiku: obloha `from` a přes ni obloha `to` s průhledností `mix` (0–1). */
export type AuraBlend = { readonly from: AuraPhase; readonly to: AuraPhase; readonly mix: number };

/**
 * Plynulá aura v okamžiku `at` (ms): mezi dvěma sousedními body dne se oblohy prolínají
 * podle uplynulého podílu. Mimo body (hluboká noc) je čistá noc.
 */
export function auraBlend(at: number, sun: SunTimes): AuraBlend {
  const times = auraPhases.map((phase) => phase.at(sun));
  const index = times.findLastIndex((time) => time <= at);
  const next = index + 1;

  if (index < 0 || next >= times.length) {
    return { from: auraPhases[0], to: auraPhases[0], mix: 0 };
  }

  return { from: auraPhases[index], to: auraPhases[next], mix: (at - times[index]) / (times[next] - times[index]) };
}
