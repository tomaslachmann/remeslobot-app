// Medián a p90 (lineární interpolace mezi pořadovými hodnotami).
export type Summary = { n: number; median: number | null; p90: number | null };

export function quantile(sorted: readonly number[], q: number): number | null {
  if (sorted.length === 0) return null;
  const position = (sorted.length - 1) * q;
  const low = Math.floor(position);
  const high = Math.ceil(position);
  return sorted[low]! + (sorted[high]! - sorted[low]!) * (position - low);
}

export function summarize(values: readonly (number | null | undefined)[]): Summary {
  const sorted = values.filter((value): value is number => typeof value === 'number' && Number.isFinite(value)).sort((a, b) => a - b);
  return { n: sorted.length, median: quantile(sorted, 0.5), p90: quantile(sorted, 0.9) };
}

export const share = (values: readonly number[], predicate: (value: number) => boolean): string =>
  values.length === 0 ? '–' : `${Math.round((values.filter(predicate).length / values.length) * 100)} %`;
