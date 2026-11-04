import { orbStates, type OrbState } from './orbStates';

/** Co koule ve stavu hraje: otáčení přechodu, dýchání a plynulou změnu velikosti. */
export type OrbMotion = { readonly spin: boolean; readonly breathe: boolean; readonly animateScale: boolean };

/**
 * Pohyb koule. Při zapnutém „Omezit pohyb“ se koule nehýbe vůbec: neotáčí se, nedýchá a
 * velikost stavu nastaví hned bez animace (rozhodnutí manažera k #424, přístupnost).
 */
export function orbMotion(state: OrbState, reduceMotion: boolean): OrbMotion {
  const moves = orbStates[state].moves && !reduceMotion;

  return { spin: moves, breathe: moves, animateScale: !reduceMotion };
}
