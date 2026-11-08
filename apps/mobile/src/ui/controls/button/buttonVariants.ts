import { colors, outlineWidths, type TextColor } from '@/ui/theme';
import type { FrameLook, Outline } from '@/ui/controls/frame/frameStyle';
import type { ButtonShapeName } from './buttonShapes';

/**
 * Vzhled tlačítka v jednom stavu: rám (podklad `null` je odkaz bez plochy, stojí na papíru)
 * a barva popisku.
 */
export type ButtonLook = FrameLook & { readonly label: TextColor };

/** Vzhled varianty v klidu, při stisku a vypnuté. */
export type ButtonLooks = { readonly idle: ButtonLook; readonly pressed: ButtonLook; readonly disabled: ButtonLook };

/** Varianta tlačítka: tvar (pilulka, nebo podtržený odkaz) a vzhled ve stavech. */
export type ButtonVariant = ButtonLooks & { readonly shape: ButtonShapeName };

const strong = (width: number): Outline => ({ line: colors.line.strong, width });

/**
 * Registr variant tlačítka podle návrhu („Tlačítka“: čtyři typy, nic jiného; v 7e k nim patří
 * Odpověď, bublina čekající na ťuknutí). Tlačítka jsou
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
  /**
   * Navrhovaná odpověď (návrh „Odpovědi a bubliny“): bílá bublina s jemnou linkou; při stisku
   * linka ztmavne na inkoust jako u „Zavolám mu sám.“ v návrhu.
   */
  reply: {
    shape: 'reply',
    idle: { background: colors.fill.paper, label: colors.text.ink, outline: { line: colors.line.control, width: outlineWidths.idle } },
    pressed: { background: colors.fill.paper, label: colors.text.ink, outline: strong(outlineWidths.idle) },
    disabled: { background: colors.fill.paper, label: colors.disabled.text, outline: { line: colors.disabled.line, width: outlineWidths.idle } },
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
