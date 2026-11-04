/**
 * Role barvy jako značka na typu: barva textu, výplně a okraje jsou různé typy, takže registr
 * (tlačítko, stav, člověk) nevezme okraj nebo výplň jako barvu textu. Hodnota zůstává
 * `#rrggbb`, React Native ji bere beze změny.
 */
declare const role: unique symbol;

type RoleColor<Role extends string> = string & { readonly [role]: Role };

/** Barva textu; každá má v `textPairs` podklady s kontrastem aspoň 4.5 : 1. */
export type TextColor = RoleColor<'text'>;

/** Barva plochy, na které stojí text nebo ikona. */
export type FillColor = RoleColor<'fill'>;

/** Barva okraje a oddělovače; nikdy text. */
export type LineColor = RoleColor<'line'>;

export const textColor = (hex: string) => hex as TextColor;

export const fillColor = (hex: string) => hex as FillColor;

export const lineColor = (hex: string) => hex as LineColor;
