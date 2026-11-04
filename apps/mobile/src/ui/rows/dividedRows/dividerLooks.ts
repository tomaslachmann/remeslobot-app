import { colors, spacing, type LineColor } from '../../theme';

/** Vzhled oddělovače mezi řádky: barva linky a odsazení od okrajů. */
export type DividerLook = { readonly line: LineColor; readonly inset: number };

/**
 * Registr vzhledu oddělovačů (rozhodnutí manažera k #427, S6 z review): karta widgetu má
 * jemnou linku (`line.subtle`) přes celou šířku (návrh „Widget“), přihrádky Šuplíku linku
 * (`line.divider`) odsazenou 16 z obou stran (obrazovky 11d až 11i). Nový vzhled = nový záznam tady.
 */
export const dividerLooks = {
  widget: { line: colors.line.subtle, inset: 0 },
  drawer: { line: colors.line.divider, inset: spacing.l },
} as const satisfies Record<string, DividerLook>;

export type DividerLookName = keyof typeof dividerLooks;
