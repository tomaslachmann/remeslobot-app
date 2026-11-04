import type { FillColor } from './roles';

declare const ember: unique symbol;

/**
 * Žár a barvy koule (návrh 8a, rozhodnutí Q9). Je to neprůhledný typ, ne řetězec: do stylu,
 * do `FillColor`, `TextColor` ani `LineColor` ho `tsc` nepustí. Barvu z něj vydá jen místo
 * z výslovného seznamu `emberPlaces`, takže Žár jinde (kurzor pole, odznak, tlačítko) neprojde
 * typovou kontrolou bez ohledu na to, jak se k tokenu kód dostane.
 */
export type EmberColor = { readonly [ember]: true };

export const emberColor = (hex: string) => hex as unknown as EmberColor;

/** Barva pro místo ze seznamu; registr místa může míchat Žár s běžnými výplněmi. */
const paint = (color: FillColor | EmberColor) => color as unknown as FillColor;

/**
 * Výslovný seznam míst, kde smí být Žár (Q9). Nové místo je nový záznam a rozhodnutí
 * zakladatele, ne výjimka v kódu.
 */
export const emberPlaces = {
  /** Koule Báry a její stavy (#424). */
  orb: paint,
  /** Tlačítko nahrávání: Bára poslouchá (#423). */
  recordButton: paint,
} as const;

/**
 * Hodnota Žáru jen pro přehled tokenů ve Storybooku (`theme/stories`). Není to místo
 * v aplikaci; index tokenů ji neexportuje.
 */
export const emberTokenSwatch = (color: EmberColor) => color as unknown as string;
