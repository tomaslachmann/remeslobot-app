import { appendFileSync } from 'node:fs';
import type { ExportDocument, ExportItem } from './exportDocument.ts';
import { record } from './record.ts';
import { redact } from './redact.ts';
import { itemState } from './suite.ts';
import { failureReason, passes, type ClaimVerdict } from './verdicts.ts';

/**
 * Verdikty soudce (#566). „Neposouzeno“ je položka bez verdiktu soudce (chybějící klíč, limit útraty,
 * nedokončená nebo nečitelná odpověď) a nikdy se nepočítá jako úspěch. Do pass^k verdikty převede
 * `evals:conclude` (ADR 0045, #569).
 */

/** TODO(#124): `sol_*` nese verdikt libovolného soudce; přejmenovat spolu s `evals:conclude` (format_version 2). */
export type Row = {
  id: string;
  case: string;
  kind: string;
  status: 'judged' | 'not_judged' | 'not_generated';
  sol_pass: boolean | null;
  sol_verdicts: ClaimVerdict[];
  sol_reason: string;
  naturalness: number | null;
  cost: number | null;
};

type GradingLike = { reason?: string; metadata?: Record<string, unknown>; componentResults?: GradingLike[] };

export type ResultLike = { vars?: Record<string, unknown>; error?: string | null; gradingResult?: GradingLike | null };

export function rows(items: ExportItem[], results: ResultLike[]): Row[] {
  const byId = new Map<unknown, ResultLike>(results.map((result) => [result.vars?.item_id, result]));

  return items.map((item): Row => {
    const base = { id: item.id, case: item.case, kind: item.kind, sol_pass: null, sol_verdicts: [], naturalness: null, cost: null };
    const state = itemState(item);
    if (state === 'not_generated') {
      return { ...base, status: 'not_generated', sol_reason: 'věta nevznikla' };
    }
    if (state === 'not_judged') {
      return { ...base, status: 'not_judged', sol_reason: 'položka nemá známý druh nebo tvrzení' };
    }
    const result = byId.get(item.id);
    const grading = result?.gradingResult?.componentResults?.[0] ?? result?.gradingResult ?? null;
    const sol = record(grading?.metadata?.judge);
    const reason = redact(grading?.reason ?? result?.error ?? 'soudce nedoběhl');
    if (!Array.isArray(sol.verdicts)) {
      return { ...base, status: 'not_judged', sol_reason: reason };
    }
    const verdicts = sol.verdicts as ClaimVerdict[];

    return {
      ...base,
      status: 'judged',
      sol_pass: passes(verdicts),
      sol_verdicts: verdicts,
      sol_reason: redact(failureReason(verdicts)),
      naturalness: typeof sol.naturalness === 'number' ? sol.naturalness : null,
      cost: typeof sol.cost === 'number' ? sol.cost : null,
    };
  });
}

/** Počty neúplných běhů evalu podle stavu; `completed` je jediný úplný. */
export function incompleteRuns(document: ExportDocument): Record<string, number> {
  const counts: Record<string, number> = {};
  for (const { status } of document.runs) {
    if (status !== 'completed') {
      counts[status] = (counts[status] ?? 0) + 1;
    }
  }

  return counts;
}

const countsText = (counts: Record<string, number>) => Object.entries(counts).map(([status, count]) => `${status} ${count}`).join(', ');

/** Proč výsledek nejde brát jako celý. `null` = všechno posouzeno; verdikt „neplatí“ je výsledek, ne chyba. */
export function notJudgedReason(list: Row[], incomplete: Record<string, number>): string | null {
  const notJudgedCount = list.filter((row) => row.status === 'not_judged').length;
  const reasons = [
    ...(list.some((row) => row.status === 'judged') ? [] : ['žádná položka nemá verdikt soudce']),
    ...(notJudgedCount > 0 ? [`položky bez verdiktu: ${notJudgedCount}`] : []),
    ...(Object.keys(incomplete).length > 0 ? [`neúplné běhy evalu: ${countsText(incomplete)}`] : []),
  ];

  return reasons.length === 0 ? null : reasons.join('; ');
}

/** Všechny běhy doběhly a žádný soudce nepotřebuje (samé pevné kontroly). Prázdný export bez běhů je chyba, ne tohle. */
export const nothingToJudge = (document: ExportDocument): boolean =>
  document.items.length === 0 && document.runs.length > 0 && document.runs.every((run) => run.status === 'completed');

const HEADING = '## Soudce evalů (promptfoo)';

export const notJudgedLine = (reason: string) => `**Neposouzeno:** ${redact(reason)}. Nic z toho není úspěch.`;

export const usdText = (amount: number | null) => (amount === null ? 'neznámá' : `${amount.toFixed(6)} USD`);

export const spendText = (spend: number | null) => `Útrata soudce: ${usdText(spend)}.`;

export const cell = (text: string, limit = 200) => text.replace(/\|/g, '\\|').replace(/\s+/g, ' ').slice(0, limit);

const label = (pass: boolean | null) => (pass === null ? '–' : pass ? 'platí' : 'neplatí');

const solLabel = (row: Row) => ({ judged: label(row.sol_pass), not_judged: '**neposouzeno**', not_generated: 'bez textu' })[row.status];

export function markdown(list: Row[], spend: number | null, incomplete: Record<string, number>): string {
  const judged = list.filter((row) => row.status === 'judged');
  const notJudgedCount = list.filter((row) => row.status === 'not_judged').length;
  const reason = notJudgedReason(list, incomplete);
  const lines = [
    HEADING,
    '',
    ...(reason === null ? [] : [notJudgedLine(reason), '']),
    `Posouzeno ${judged.length}, **neposouzeno ${notJudgedCount}**, bez textu ${list.length - judged.length - notJudgedCount}. ${spendText(spend)}`,
    'Výsledek běhu (pass^k) je až v závěru `evals:conclude`.',
    '',
    '| Položka | Soudce | Důvod soudce |',
    '|---|---|---|',
    ...list.map((row) => `| ${cell(row.id)} | ${solLabel(row)} | ${cell(row.sol_reason)} |`),
  ];

  return `${lines.join('\n')}\n`;
}

export const nothingToJudgeText = `${HEADING}\n\nNic k posouzení: všechny běhy doběhly a žádný na soudce nečeká.\n`;

/** Shrnutí běhu bez výsledku. `spend` jen když soudce začal: co se stihlo zaplatit, se nesmí ztratit. */
export function notJudged(reason: string, spend?: number | null): string {
  return `${HEADING}\n\n${notJudgedLine(reason)}\n${spend === undefined ? '' : `\n${spendText(spend)}\n`}`;
}

/** Výpis do logu a do shrnutí běhu. */
export function report(text: string, summaryFile: string | undefined): void {
  process.stdout.write(text);
  if (summaryFile) {
    appendFileSync(summaryFile, `\n${text}`);
  }
}
