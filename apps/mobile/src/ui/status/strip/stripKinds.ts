import type { IconName } from '@/ui/icon/icons';
import { colors, type FillColor, type TextColor } from '@/ui/theme';

/**
 * Vzhled proužku: podklad, ikona a její barva a jestli ho čtečka ohlásí, když se objeví
 * (`useAnnouncement`, na iOS i Androidu jednou). Text je vždy měkký inkoust.
 */
export type StripKind = { readonly background: FillColor; readonly icon: IconName; readonly tint: TextColor; readonly announce: boolean };

/**
 * Registr proužků s informací (návrh „Stavy a odznaky“): obecné upozornění na jantarovém podkladu
 * stavu Pozor s výstrahou se ohlásí; `offline` je stejný podklad s ikonou cloud-slash a je jen pro
 * stav bez signálu (lišta „nejsi online“); neutrální informace na měkké
 * Ploše s okem (kdo vidí zprávy) se jen přečte. Čekající karta (#650) je na podkladu Pozor se
 * zvonkem; proužek se sám neohlašuje, připnutí ohlásí `usePinnedCard` jednou a kartu `fresh`
 * vůbec (TODO(#652): návrh upozornění). Upozornění na trvalý stav (zákaz kontaktu, #1038) je na podkladu
 * Pozor s trojúhelníkem a neohlašuje se: čtečka ho přečte na místě. Nepřítomnost (#1608, návrh 26b) je
 * na podkladu Pozor s letadlem a neohlašuje se: řemeslník o ní ví, je to jeho dohoda s Bárou.
 */
export const stripKinds = {
  warning: { background: colors.status.attention.background, icon: 'warningTriangle', tint: colors.status.attention.foreground, announce: true },
  offline: { background: colors.status.attention.background, icon: 'cloudSlash', tint: colors.status.attention.foreground, announce: true },
  info: { background: colors.fill.surfaceSoft, icon: 'eye', tint: colors.text.ink, announce: false },
  waiting: { background: colors.status.attention.background, icon: 'bell', tint: colors.status.attention.foreground, announce: false },
  caution: { background: colors.status.attention.background, icon: 'warningTriangle', tint: colors.status.attention.foreground, announce: false },
  absence: { background: colors.status.attention.background, icon: 'airplane', tint: colors.status.attention.foreground, announce: false },
} as const satisfies Record<string, StripKind>;

export type StripKindName = keyof typeof stripKinds;
