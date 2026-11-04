import type { JobResult } from './run-job.ts';

// Popis statusu má na GitHubu nejvýš 140 znaků.
export const DESCRIPTION_LIMIT = 140;

export function formatDuration(ms: number): string {
  const seconds = Math.round(ms / 1000);
  if (seconds < 60) return `${seconds} s`;
  return `${Math.floor(seconds / 60)} min ${String(seconds % 60).padStart(2, '0')} s`;
}

function shorten(text: string, limit: number): string {
  return text.length <= limit ? text : `${text.slice(0, Math.max(0, limit - 1))}…`;
}

const verdicts: Record<JobResult['outcome'], string> = {
  success: 'Prošlo',
  failure: 'Selhalo',
  error: 'Nedoběhlo',
};

// Popis výsledného statusu: verdikt s časem, u selhání zkrácená příčina a cesta k logu (relativně
// ke kořeni repa se skriptem). Příčina je jméno kroku a kód, nikdy výstup ani hodnoty proměnných.
export function describe(result: JobResult, logPath: string): string {
  const head = `${verdicts[result.outcome]} za ${formatDuration(result.durationMs)} (lokální CI)`;
  if (result.cause === undefined) return shorten(head, DESCRIPTION_LIMIT);
  const tail = ` · log ${logPath}`;
  return `${shorten(`${head}: ${result.cause}`, DESCRIPTION_LIMIT - tail.length)}${tail}`.slice(0, DESCRIPTION_LIMIT);
}

// Souhrnná tabulka na konec běhu.
export function summary(results: JobResult[], logPath: (result: JobResult) => string): string {
  const rows = results.map((result) => [result.job, verdicts[result.outcome], formatDuration(result.durationMs), result.cause ?? '', logPath(result)]);
  const header = ['job', 'výsledek', 'čas', 'příčina', 'log'];
  const widths = header.map((title, column) => Math.max(title.length, ...rows.map((row) => row[column]!.length)));
  const line = (cells: string[]): string => cells.map((cell, column) => cell.padEnd(widths[column]!)).join('  ').trimEnd();
  return [line(header), line(widths.map((width) => '-'.repeat(width))), ...rows.map(line)].join('\n');
}
