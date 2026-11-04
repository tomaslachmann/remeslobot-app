import { auraBlend, type AuraBlend } from './auraPhases';
import { prague, sunTimes } from './sun/sunTimes';

const day = 86_400_000;

/**
 * Aura v Praze v okamžiku `at`. Body fází bere ze slunce předchozího, toho a dalšího dne:
 * v létě padne noc až za sluneční půlnoc, takže okamžik po ní ještě dobíhá v prolínání
 * předchozího dne a aura neskočí.
 */
export function auraAt(at: Date): AuraBlend {
  const instant = at.getTime();

  return auraBlend(
    instant,
    [-1, 0, 1].map((offset) => sunTimes(instant + offset * day, prague)),
  );
}
