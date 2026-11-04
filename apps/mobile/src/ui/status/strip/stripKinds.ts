import { colors, type FillColor, type TextColor } from '../../theme';

/** Vzhled proužku: podklad a barva ikony. Text je vždy měkký inkoust (`colors.text.inkSoft`). */
export type StripKind = { readonly background: FillColor; readonly icon: TextColor };

/**
 * Registr proužků s informací (návrh „Stavy a odznaky“): upozornění na jantarovém podkladu
 * stavu Pozor (bez signálu) a neutrální informace na měkké Ploše (kdo vidí zprávy).
 * TODO(#423): ikony z návrhu (cloud-slash a eye, bold 17) přidá komponenta ikon z #423.
 */
export const stripKinds = {
  warning: { background: colors.status.attention.background, icon: colors.status.attention.foreground },
  info: { background: colors.fill.surfaceSoft, icon: colors.text.ink },
} as const satisfies Record<string, StripKind>;

export type StripKindName = keyof typeof stripKinds;
