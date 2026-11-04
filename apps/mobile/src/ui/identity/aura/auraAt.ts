import { auraBlend, type AuraBlend } from './auraPhases';
import { prague, sunTimes } from './sun/sunTimes';

const day = 86_400_000;

/**
 * Aura v Praze v okamžiku `at`. Body fází bere ze slunce předchozího a toho dne: v létě padne
 * noc až za sluneční půlnoc, takže okamžik po ní ještě dobíhá v prolínání předchozího dne
 * a aura neskočí. Další den není potřeba: začíná nocí, stejně jako čistá noc po posledním bodu.
 */
export function auraAt(at: Date): AuraBlend {
  const instant = at.getTime();

  return auraBlend(
    instant,
    [-1, 0].map((offset) => sunTimes(instant + offset * day, prague)),
  );
}
