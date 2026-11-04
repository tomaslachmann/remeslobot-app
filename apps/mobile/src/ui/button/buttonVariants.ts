import { colors, type FillColor, type TextColor } from '../theme';

/** Podklad a text tlačítka v jednom stavu. Text je jen barva textu, ne okraj ani výplň. */
export type ButtonLook = { readonly background: FillColor; readonly label: TextColor };

/** Varianta tlačítka: vzhled v klidu, při stisku a vypnutá (návrh „Tlačítka“). */
export type ButtonVariant = { readonly idle: ButtonLook; readonly pressed: ButtonLook; readonly disabled: ButtonLook };

/**
 * Registr variant tlačítka. Tlačítka jsou jen inkoust, šedá a obrys, barevné tlačítko
 * neexistuje a Žár na tlačítku nikdy (návrh 8b, pravidlo 4). Outline a link přidá ticket
 * ovládání (#423) jako další záznam; komponenta se podle varianty nevětví.
 */
export const buttonVariants = {
  /** Jedna hlavní akce na obrazovce. */
  primary: {
    idle: { background: colors.fill.ink, label: colors.text.onInk },
    pressed: { background: colors.fill.inkPressed, label: colors.text.onInk },
    disabled: { background: colors.disabled.fill, label: colors.text.onInk },
  },
  /** Vedlejší akce. */
  secondary: {
    idle: { background: colors.fill.surface, label: colors.text.ink },
    pressed: { background: colors.fill.surfacePressed, label: colors.text.ink },
    disabled: { background: colors.fill.surfaceSoft, label: colors.disabled.text },
  },
} as const satisfies Record<string, ButtonVariant>;

export type ButtonVariantName = keyof typeof buttonVariants;
