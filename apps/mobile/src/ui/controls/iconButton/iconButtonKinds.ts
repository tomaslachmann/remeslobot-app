import type { IconName } from '@/ui/icon/icons';
import { colors, iconButtonSizes, type EmberColor, type FillColor, type TextColor } from '@/ui/theme';

/** Kruh kolem tlačítka: barva a šířka (nahrávání má Žár na 20 %). */
export type IconButtonHalo = { readonly fill: FillColor | EmberColor; readonly width: number };

/** Druh ikonového tlačítka: kruh, ikona, barvy a popisek pro čtečku. */
export type IconButtonKind = {
  readonly size: number;
  readonly iconSize: number;
  readonly icon: IconName;
  /** Popisek pro čtečku; tlačítko nemá viditelný text. */
  readonly label: string;
  /** Podklad; Žár (`EmberColor`) smí jen tlačítko nahrávání, vykreslí ho `emberPlaces.recordButton`. */
  readonly background: FillColor | EmberColor;
  readonly pressedBackground: FillColor | EmberColor;
  readonly tint: TextColor;
  readonly halo: IconButtonHalo | null;
};

/**
 * Registr ikonových tlačítek z návrhu („Ikonová · mikrofon 52, zpět 44, zavřít 44“, lišta
 * „Zeptej se Báry“).
 * Nahrávání je Bára, která poslouchá, proto jako jediné smí mít Žár (8a). Stisk návrh
 * nekreslí; podklad ztmavne jako u primary a secondary. Nový druh = nový záznam.
 */
export const iconButtonKinds = {
  microphone: {
    ...iconButtonSizes.microphone,
    icon: 'microphone',
    label: 'Mluvit',
    background: colors.fill.ink,
    pressedBackground: colors.fill.inkPressed,
    tint: colors.text.onInk,
    halo: null,
  },
  recording: {
    size: iconButtonSizes.recording.size,
    iconSize: iconButtonSizes.recording.iconSize,
    icon: 'stop',
    label: 'Zastavit nahrávání',
    background: colors.bara.ember,
    // Při stisku zůstává Žár: tmavší Žár návrh nemá a vymyšlený odstín by byl nová barva Báry
    // mimo paletu (8a).
    pressedBackground: colors.bara.ember,
    tint: colors.text.onInk,
    halo: { fill: colors.bara.ember, width: iconButtonSizes.recording.halo },
  },
  /** Mikrofon vedle pole, do kterého píšeš: ustoupí na plochu (návrh 12a „Píšeš“). */
  microphoneQuiet: {
    ...iconButtonSizes.microphone,
    icon: 'microphone',
    label: 'Mluvit',
    background: colors.fill.surface,
    pressedBackground: colors.fill.surfacePressed,
    tint: colors.text.ink,
    halo: null,
  },
  /** Odeslat vedle lišty při nahrávání (návrh „Hlas · nahrávání“). */
  send: {
    ...iconButtonSizes.send,
    icon: 'arrowUp',
    label: 'Odeslat',
    background: colors.fill.ink,
    pressedBackground: colors.fill.inkPressed,
    tint: colors.text.onInk,
    halo: null,
  },
  /** Odeslat v poli, když píšeš (návrh 12a „Píšeš“). */
  sendInline: {
    ...iconButtonSizes.sendInline,
    icon: 'arrowUp',
    label: 'Odeslat',
    background: colors.fill.ink,
    pressedBackground: colors.fill.inkPressed,
    tint: colors.text.onInk,
    halo: null,
  },
  /** Foťák v poli lišty (návrh 29j): v klidu splyne s Plochou pole. */
  camera: {
    ...iconButtonSizes.camera,
    icon: 'camera',
    label: 'Přidat fotku',
    background: colors.fill.surface,
    pressedBackground: colors.fill.surfacePressed,
    tint: colors.text.ink,
    halo: null,
  },
  approvalOptions: {
    ...iconButtonSizes.back,
    icon: 'caretDown',
    label: 'Příště se neptat',
    background: colors.fill.ink,
    pressedBackground: colors.fill.inkPressed,
    tint: colors.text.onInk,
    halo: null,
  },
  back: {
    ...iconButtonSizes.back,
    icon: 'back',
    label: 'Zpět',
    background: colors.fill.surface,
    pressedBackground: colors.fill.surfacePressed,
    tint: colors.text.ink,
    halo: null,
  },
  close: {
    ...iconButtonSizes.close,
    icon: 'close',
    label: 'Zavřít',
    background: colors.fill.surface,
    pressedBackground: colors.fill.surfacePressed,
    tint: colors.text.ink,
    halo: null,
  },
  /** Zrušit běžící hledání vpravo v liště „Bára hledá“ (návrh 12a). */
  cancelSearch: {
    ...iconButtonSizes.cancelSearch,
    icon: 'close',
    label: 'Zrušit hledání',
    background: colors.fill.surface,
    pressedBackground: colors.fill.surfacePressed,
    tint: colors.text.ink,
    halo: null,
  },
} as const satisfies Record<string, IconButtonKind>;

export type IconButtonKindName = keyof typeof iconButtonKinds;
