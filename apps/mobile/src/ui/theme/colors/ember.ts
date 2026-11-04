import type { FillColor } from './roles';

declare const ember: unique symbol;

/**
 * Žár a barvy koule (návrh 8a, rozhodnutí Q9). Je to neprůhledný typ, ne řetězec: přímo do
 * stylu ani do `FillColor`, `TextColor` a `LineColor` ho `tsc` nepustí. Barvu z něj vydá
 * místo ze seznamu `emberPlaces`.
 */
export type EmberColor = { readonly [ember]: true };

export const emberColor = (hex: string) => hex as unknown as EmberColor;

/** Barva pro místo ze seznamu; registr místa může míchat Žár s běžnými výplněmi. */
const paint = (color: FillColor | EmberColor) => color as unknown as FillColor;

/**
 * Výslovný seznam míst, kde smí být Žár (Q9): koule a tlačítko nahrávání. Nové místo je nový
 * záznam a rozhodnutí zakladatele, ne výjimka v kódu.
 */
export const emberPlaces = {
  /** Koule Báry a její stavy (#424). */
  orb: paint,
  /** Tlačítko nahrávání: Bára poslouchá (#423). */
  recordButton: paint,
  /**
   * Hlas při nahrávání, Bára poslouchá: rámeček lišty, vlnka a prosvícení spodku (#426).
   * Rozhodnutí manažera k #426 podle Q9 („jen na výslovném seznamu míst ‚Bára poslouchá /
   * je tady‘“).
   */
  listening: paint,
} as const;

/**
 * Hodnota Žáru jen pro přehled tokenů ve Storybooku (`theme/stories`). Není to místo
 * v aplikaci; index tokenů ji neexportuje.
 */
export const emberTokenSwatch = (color: EmberColor) => color as unknown as string;
