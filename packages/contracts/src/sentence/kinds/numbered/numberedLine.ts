import type { LineKind } from '../../lineKind.ts';

/**
 * Číslovaný bod „1. text“: číslo zůstává napsané, jak je, a čtečka ho přečte. Řádek začínající
 * datem („6. 11. obhlídka“) tak nepřijde o nic, jen se zarovná jako bod.
 */
export const numberedLine: LineKind = {
  pattern: /^\s*(\d{1,3}\.)\s+(.*)$/,
  mark: (written) => ({ shown: written, heardPrefix: `${written} ` }),
};
