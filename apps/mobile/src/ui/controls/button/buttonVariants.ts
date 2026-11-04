import { colors, outlineWidths, type FillColor, type LineColor, type TextColor } from '../../theme';
import type { ButtonShapeName } from './buttonShapes';

/** Obrys tlačítka: barva okraje a jeho šířka. */
export type ButtonOutline = { readonly line: LineColor; readonly width: number };

/**
 * Vzhled tlačítka v jednom stavu. Podklad `null` je odkaz bez plochy (stojí na papíru),
 * text je jen barva textu, okraj jen barva okraje.
 */
export type ButtonLook = { readonly background: FillColor | null; readonly label: TextColor; readonly outline: ButtonOutline | null };

/** Vzhled varianty v klidu, při stisku a vypnuté. */
export type ButtonLooks = { readonly idle: ButtonLook; readonly pressed: ButtonLook; readonly disabled: ButtonLook };

/** Varianta tlačítka: tvar (pilulka, nebo podtržený odkaz) a vzhled ve stavech. */
export type ButtonVariant = ButtonLooks & { readonly shape: ButtonShapeName };

const strong = (width: number): ButtonOutline => ({ line: colors.line.strong, width });

/**
 * Registr variant tlačítka podle návrhu („Tlačítka“: čtyři typy, nic jiného). Tlačítka jsou
 * jen inkoust, šedá a obrys, barevné tlačítko neexistuje a Žár na tlačítku nikdy (8b,
 * pravidlo 4). Nevratná akce („Smazat účet“) je odkaz v barvě stavu Nevratné, jak ho
 * návrh kreslí. Komponenta se podle varianty nevětví.
 */
export const buttonVariants = {
  /** Jedna hlavní akce na obrazovce nebo ve widgetu (schválení). */
  primary: {
    shape: 'pill',
    idle: { background: colors.fill.ink, label: colors.text.onInk, outline: null },
    pressed: { background: colors.fill.inkPressed, label: colors.text.onInk, outline: null },
    disabled: { background: colors.disabled.fill, label: colors.text.onInk, outline: null },
  },
  /** Vedlejší akce vedle sebe (Navigovat, Stáhnout). */
  secondary: {
    shape: 'pill',
    idle: { background: colors.fill.surface, label: colors.text.ink, outline: null },
    pressed: { background: colors.fill.surfacePressed, label: colors.text.ink, outline: null },
    disabled: { background: colors.fill.surfaceSoft, label: colors.disabled.text, outline: null },
  },
  /** Alternativa k primary (Apple, Google, Připojit). */
  outline: {
    shape: 'pill',
    idle: { background: colors.fill.paper, label: colors.text.ink, outline: strong(outlineWidths.idle) },
    pressed: { background: colors.fill.surfaceSoft, label: colors.text.ink, outline: strong(outlineWidths.pressed) },
    disabled: { background: colors.fill.paper, label: colors.disabled.text, outline: { line: colors.disabled.line, width: outlineWidths.idle } },
  },
  /** Únik nebo odklad („Teď ne“, „Už mám účet“). */
  link: {
    shape: 'link',
    idle: { background: null, label: colors.text.ink, outline: null },
    pressed: { background: null, label: colors.text.ink, outline: null },
    disabled: { background: null, label: colors.disabled.text, outline: null },
  },
  /** Nevratná akce jako odkaz („Smazat účet“). */
  irreversibleLink: {
    shape: 'link',
    idle: { background: null, label: colors.status.irreversible.foreground, outline: null },
    pressed: { background: null, label: colors.status.irreversible.foreground, outline: null },
    disabled: { background: null, label: colors.disabled.text, outline: null },
  },
} as const satisfies Record<string, ButtonVariant>;

export type ButtonVariantName = keyof typeof buttonVariants;
