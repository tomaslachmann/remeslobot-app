import type { IconName } from '../../icon/icons';
import { colors, type FillColor, type TextColor } from '../../theme';

/**
 * Vzhled proužku: podklad, ikona a její barva a jestli ho čtečka ohlásí, když se objeví
 * (`useAnnouncement`, na iOS i Androidu jednou). Text je vždy měkký inkoust.
 */
export type StripKind = { readonly background: FillColor; readonly icon: IconName; readonly tint: TextColor; readonly announce: boolean };

/**
 * Registr proužků s informací (návrh „Stavy a odznaky“): upozornění na jantarovém podkladu
 * stavu Pozor s ikonou cloud-slash (bez signálu) se ohlásí; neutrální informace na měkké
 * Ploše s okem (kdo vidí zprávy) se jen přečte.
 */
export const stripKinds = {
  warning: { background: colors.status.attention.background, icon: 'cloudSlash', tint: colors.status.attention.foreground, announce: true },
  info: { background: colors.fill.surfaceSoft, icon: 'eye', tint: colors.text.ink, announce: false },
} as const satisfies Record<string, StripKind>;

export type StripKindName = keyof typeof stripKinds;
