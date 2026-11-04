import { colors, type FillColor, type TextColor } from '../../theme';

/** Vzhled dlaždice s datem: podklad, zkratka dne a číslo dne. */
export type DayLook = { readonly background: FillColor; readonly dayName: TextColor; readonly dayNumber: TextColor };

/**
 * Registr vzhledu dlaždice dne (návrh „Řádek dne“): dnešek je tmavý, ostatní dny šedé.
 * Řádek se podle dne nevětví, bere vzhled odsud.
 */
export const dayLooks = {
  today: { background: colors.fill.ink, dayName: colors.text.onInkSoft, dayNumber: colors.text.onInk },
  earlier: { background: colors.fill.surfaceSoft, dayName: colors.text.gray, dayNumber: colors.text.ink },
} as const satisfies Record<string, DayLook>;

export type DayLookName = keyof typeof dayLooks;
