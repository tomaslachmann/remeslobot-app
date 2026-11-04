import { oklch, toHex, type Oklch } from './oklch';

/**
 * Stavy (návrh 8a): tři, vždy se slovem, nikdy jen barvou (8b, pravidlo 3). Odstíny stavů
 * (žlutá 60–75, zelená 155, červená 25) leží mimo odstíny lidí, takže se nepletou.
 * Nový stav = nový záznam tady; komponenty se podle stavu nevětví.
 */
export type StatusTone = { readonly background: Oklch; readonly foreground: Oklch };

export const statusTones = {
  /** Pozor: chybí údaj, po splatnosti, Bára neví. */
  attention: { background: oklch(0.965, 0.03, 75), foreground: oklch(0.48, 0.11, 60) },
  /** Hotovo: zaplaceno, potvrzeno, vyřízeno. */
  done: { background: oklch(0.965, 0.03, 155), foreground: oklch(0.45, 0.1, 155) },
  /** Nevratné: dobropis, smazání, Bára se spletla; i chyba. */
  irreversible: { background: oklch(0.965, 0.025, 25), foreground: oklch(0.5, 0.17, 25) },
} as const satisfies Record<string, StatusTone>;

export type Status = keyof typeof statusTones;

export type StatusColor = { readonly background: string; readonly foreground: string };

export const statusColors = Object.fromEntries(
  Object.entries(statusTones).map(([status, tone]) => [status, { background: toHex(tone.background), foreground: toHex(tone.foreground) }]),
) as Record<Status, StatusColor>;
