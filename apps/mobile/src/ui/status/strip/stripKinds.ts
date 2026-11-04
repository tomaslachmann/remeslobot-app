import { colors, type FillColor, type TextColor } from '../../theme';

/**
 * Vzhled proužku: podklad, barva ikony a jak ho ohlásí čtečka (Android `accessibilityLiveRegion`;
 * upozornění se ohlásí samo, když se objeví). Text je vždy měkký inkoust (`colors.text.inkSoft`).
 */
export type StripKind = { readonly background: FillColor; readonly icon: TextColor; readonly liveRegion: 'polite' | 'none' };

/**
 * Registr proužků s informací (návrh „Stavy a odznaky“): upozornění na jantarovém podkladu
 * stavu Pozor (bez signálu) a neutrální informace na měkké Ploše (kdo vidí zprávy).
 * TODO(#423): ikony z návrhu (cloud-slash a eye, bold 17) přidá komponenta ikon z #423.
 */
export const stripKinds = {
  warning: { background: colors.status.attention.background, icon: colors.status.attention.foreground, liveRegion: 'polite' },
  info: { background: colors.fill.surfaceSoft, icon: colors.text.ink, liveRegion: 'none' },
} as const satisfies Record<string, StripKind>;

export type StripKindName = keyof typeof stripKinds;
