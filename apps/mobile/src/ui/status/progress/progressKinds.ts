import { colors, type FillColor } from '../../theme';

/**
 * Tvar a barvy průběhu: výška, mezera mezi hotovou částí a zbytkem, zaoblení hotové části,
 * dráha (prosvítá mezerou a pod zaoblením), hotová část a zbytek.
 */
export type ProgressKind = {
  readonly height: number;
  readonly gap: number;
  readonly valueRadius: number;
  readonly track: FillColor;
  readonly value: FillColor;
  readonly rest: FillColor;
};

/**
 * Registr průběhů (návrh „Stavy a odznaky“): tenký průběh 4 se zaoblenou hotovou částí na
 * šedé dráze a dělený průběh 10, kde hotovou část a zbytek dělí mezera 2 v barvě Papíru.
 */
export const progressKinds = {
  line: { height: 4, gap: 0, valueRadius: 2, track: colors.progress.track, value: colors.progress.value, rest: colors.progress.track },
  split: { height: 10, gap: 2, valueRadius: 0, track: colors.fill.paper, value: colors.progress.value, rest: colors.progress.rest },
} as const satisfies Record<string, ProgressKind>;

export type ProgressKindName = keyof typeof progressKinds;

/** Hotový podíl 0–1; hodnota mimo rozsah se ořízne, prázdný celek je nula. */
export function progressShare(done: number, total: number): number {
  return total > 0 ? Math.min(1, Math.max(0, done / total)) : 0;
}

/** Hodnota průběhu pro čtečku v procentech („45 procent“). */
export function progressAccessibilityValue(done: number, total: number) {
  return { min: 0, max: 100, now: Math.round(progressShare(done, total) * 100) };
}
