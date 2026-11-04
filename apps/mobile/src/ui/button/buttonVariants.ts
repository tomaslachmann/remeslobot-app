import { colors } from '../theme';

/** Podklad a text tlačítka v jednom stavu. */
export type ButtonLook = { readonly background: string; readonly label: string };

/** Varianta tlačítka: vzhled v klidu, při stisku a vypnutá (návrh „Tlačítka“). */
export type ButtonVariant = { readonly idle: ButtonLook; readonly pressed: ButtonLook; readonly disabled: ButtonLook };

/**
 * Registr variant tlačítka. Tlačítka jsou jen inkoust, šedá a obrys, barevné tlačítko
 * neexistuje (návrh 8b, pravidlo 4). Outline a link přidá ticket ovládání (#423) jako další
 * záznam; komponenta se podle varianty nevětví.
 */
export const buttonVariants = {
  /** Jedna hlavní akce na obrazovce. */
  primary: {
    idle: { background: colors.ink, label: colors.paper },
    pressed: { background: colors.inkPressed, label: colors.paper },
    disabled: { background: colors.disabled, label: colors.paper },
  },
  /** Vedlejší akce. */
  secondary: {
    idle: { background: colors.surface, label: colors.ink },
    pressed: { background: colors.surfacePressed, label: colors.ink },
    disabled: { background: colors.surfaceSoft, label: colors.disabledText },
  },
} as const satisfies Record<string, ButtonVariant>;

export type ButtonVariantName = keyof typeof buttonVariants;
