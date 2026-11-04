import { auraBlend, type AuraBlend } from './auraPhases';
import { prague, sunTimes } from './sun/sunTimes';

/** Aura v Praze v okamžiku `at`: slunce spočítá pro den, do kterého okamžik patří. */
export function auraAt(at: Date): AuraBlend {
  const instant = at.getTime();

  return auraBlend(instant, sunTimes(instant, prague));
}
