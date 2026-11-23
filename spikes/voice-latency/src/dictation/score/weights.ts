// Váhy a vyřazovací podmínky z docs/research/dictation-stt-spike.md oddíl 3.2 (přijal zakladatel 23. 11. 2026).
export type CandidateInfo = {
  /** USD za minutu podle ceníku (oddíl 2.2). */
  usdPerMinute: number;
  /** Preview nebo deprecated model: vyřazovací podmínka. */
  preview: boolean;
};

export const CANDIDATES: Record<string, CandidateInfo> = {
  openai: { usdPerMinute: 0.0045, preview: false },
  'openai-live': { usdPerMinute: 0.017, preview: false },
  mai: { usdPerMinute: 0.009, preview: true },
  soniox: { usdPerMinute: 0.002, preview: false },
  speechmatics: { usdPerMinute: 0.0133, preview: false },
  fake: { usdPerMinute: 0, preview: false },
};

export const NOISY = ['hluk', 'auto'];
export const QUIET = ['ticho', 'ozvena'];

export const MAX_FINAL_P90_MS = 2500;
export const MIN_NUMBERS_IN_QUIET = 0.9;

export type Criterion = { key: string; label: string; weight: number; higherIsBetter: boolean };

export const CRITERIA: readonly Criterion[] = [
  { key: 'entities_noisy', label: 'M2 entity s keyterms, hluk a auto', weight: 30, higherIsBetter: true },
  { key: 'entities_quiet', label: 'M2 entity s keyterms, ticho a ozvěna', weight: 10, higherIsBetter: true },
  { key: 'wer_noisy', label: 'M1 WER, hluk a auto', weight: 10, higherIsBetter: false },
  { key: 'wer_quiet', label: 'M1 WER, ticho a ozvěna', weight: 5, higherIsBetter: false },
  { key: 'm4', label: 'M4 latence finálu p90', weight: 15, higherIsBetter: false },
  { key: 'm3', label: 'M3 latence prvního partial (medián)', weight: 5, higherIsBetter: false },
  { key: 'm5', label: 'M5 stabilita (změny na 100 slov)', weight: 10, higherIsBetter: false },
  { key: 'm2f', label: 'M2f opravy', weight: 10, higherIsBetter: true },
  { key: 'cost', label: 'cena za minutu', weight: 5, higherIsBetter: false },
];

/** Každá metrika lineárně na 0–1 mezi nejhorším a nejlepším kandidátem; chybějící hodnota = 0; všichni stejní = 1. */
export function normalizeAcross(values: ReadonlyMap<string, number | null>, higherIsBetter: boolean): Map<string, number> {
  const present = [...values.values()].filter((value): value is number => value !== null);
  const best = higherIsBetter ? Math.max(...present) : Math.min(...present);
  const worst = higherIsBetter ? Math.min(...present) : Math.max(...present);
  return new Map(
    [...values].map(([name, value]) => [name, value === null ? 0 : best === worst ? 1 : Math.abs(value - worst) / Math.abs(best - worst)]),
  );
}
