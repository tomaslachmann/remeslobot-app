import { appendFileSync } from 'node:fs';
import type { ExportDocument, ExportItem } from './exportDocument.ts';
import { judgeKind } from './kinds/registry.ts';
import { record } from './record.ts';
import { redact } from './redact.ts';
import { itemState } from './suite.ts';
import { passes, type ClaimVerdict } from './verdicts.ts';

/**
 * Verdikty Solu vedle dnešního soudce (#566). „Neposouzeno“ je položka bez verdiktu Solu (chybějící
 * klíč, limit útraty, nedokončená nebo nečitelná odpověď) a nikdy se nepočítá jako úspěch. O výsledku
 * běhu dál rozhoduje dnešní soudce; tohle shrnutí do pass^k ani `SuiteReport` nevstupuje.
 */

export type Row = {
  id: string;
  case: string;
  kind: string;
  status: 'judged' | 'not_judged' | 'not_generated';
  sol_pass: boolean | null;
  sol_verdicts: ClaimVerdict[];
  sol_reason: string;
  naturalness: number | null;
  current_pass: boolean | null;
  cost: number | null;
};

type GradingLike = { reason?: string; metadata?: Record<string, unknown>; componentResults?: GradingLike[] };

export type ResultLike = { vars?: Record<string, unknown>; error?: string | null; gradingResult?: GradingLike | null };

export function currentPass(item: ExportItem): boolean | null {
  return judgeKind(item.kind)?.currentPass(item.current_verdict) ?? null;
}

export function rows(items: ExportItem[], results: ResultLike[]): Row[] {
  const byId = new Map<unknown, ResultLike>(results.map((result) => [result.vars?.item_id, result]));

  return items.map((item): Row => {
    const base = { id: item.id, case: item.case, kind: item.kind, current_pass: currentPass(item), sol_pass: null, sol_verdicts: [], naturalness: null, cost: null };
    const state = itemState(item);
    if (state === 'not_generated') {
      return { ...base, status: 'not_generated', sol_reason: 'věta nevznikla' };
    }
    if (state === 'not_judged') {
      return { ...base, status: 'not_judged', sol_reason: 'položka nemá známý druh nebo tvrzení' };
    }
    const result = byId.get(item.id);
    const grading = result?.gradingResult?.componentResults?.[0] ?? result?.gradingResult ?? null;
    const sol = record(grading?.metadata?.sol);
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
      sol_reason: reason,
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
    ...(list.some((row) => row.status === 'judged') ? [] : ['žádná položka nemá verdikt Solu']),
    ...(notJudgedCount > 0 ? [`položky bez verdiktu: ${notJudgedCount}`] : []),
    ...(Object.keys(incomplete).length > 0 ? [`neúplné běhy evalu: ${countsText(incomplete)}`] : []),
  ];

  return reasons.length === 0 ? null : reasons.join('; ');
}

const HEADING = '## Soudce Sol (promptfoo, jen pro srovnání)';

export const notJudgedLine = (reason: string) => `**Neposouzeno:** ${redact(reason)}. Nic z toho není úspěch.`;

export const spendText = (spend: number | null) => `Útrata OpenAI: ${spend === null ? 'neznámá' : `${spend.toFixed(6)} USD`}.`;

export const cell = (text: string, limit = 200) => text.replace(/\|/g, '\\|').replace(/\s+/g, ' ').slice(0, limit);

const label = (pass: boolean | null) => (pass === null ? '–' : pass ? 'platí' : 'neplatí');

const solLabel = (row: Row) => ({ judged: label(row.sol_pass), not_judged: '**neposouzeno**', not_generated: 'bez textu' })[row.status];

export function markdown(list: Row[], spend: number | null, incomplete: Record<string, number>): string {
  const judged = list.filter((row) => row.status === 'judged');
  const notJudgedCount = list.filter((row) => row.status === 'not_judged').length;
  const differ = judged.filter((row) => row.current_pass !== null && row.current_pass !== row.sol_pass).length;
  const reason = notJudgedReason(list, incomplete);
  const lines = [
    HEADING,
    '',
    ...(reason === null ? [] : [notJudgedLine(reason), '']),
    `Posouzeno ${judged.length}, **neposouzeno ${notJudgedCount}**, bez textu ${list.length - judged.length - notJudgedCount}. Jinak než dnešní soudce: ${differ}. ${spendText(spend)}`,
    'O výsledku běhu rozhoduje dnešní soudce; verdikty Solu se do pass^k nepočítají.',
    '',
    '| Položka | Dnešní soudce | Sol | Důvod Solu |',
    '|---|---|---|---|',
    ...list.map((row) => `| ${cell(row.id)} | ${label(row.current_pass)} | ${solLabel(row)} | ${cell(row.sol_reason)} |`),
  ];

  return `${lines.join('\n')}\n`;
}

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
