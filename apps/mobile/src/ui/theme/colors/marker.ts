import { oklch, toHex } from './oklch';
import { fillColor } from './roles';

/**
 * Značka „něco se tu děje“ na dlaždici Šuplíku (návrh „Dlaždice kategorie“): tečka 8 v odstínu
 * stavu Pozor. Stojí vždy vedle slova (dluh, čeká), sama stav neříká (8b, pravidlo 3).
 */
export const markerColors = {
  attention: fillColor(toHex(oklch(0.62, 0.13, 60))),
} as const;
