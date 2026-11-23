// Pomocníci pro výpis tabulek v Markdownu.
import type { Summary } from '../../report/stats.ts';
import { ratio, type Ratio } from './aggregate.ts';

export const pct = (value: number | null, digits = 1): string => (value === null ? '–' : `${(value * 100).toFixed(digits)} %`);
export const ratioText = (r: Ratio): string => (r.total === 0 ? '–' : `${pct(ratio(r), 0)} (${r.hit}/${r.total})`);
export const msText = (value: number | null): string => (value === null ? '–' : `${Math.round(value)}`);
export const pair = (summary: Summary): string => (summary.n === 0 ? '–' : `${msText(summary.median)} / ${msText(summary.p90)}`);
export const fixed = (value: number | null, digits = 1): string => (value === null ? '–' : value.toFixed(digits));

export function table(header: readonly string[], rows: readonly (readonly string[])[]): string {
  const line = (cells: readonly string[]) => `| ${cells.join(' | ')} |`;
  return [line(header), line(header.map(() => '---')), ...rows.map(line)].join('\n');
}
