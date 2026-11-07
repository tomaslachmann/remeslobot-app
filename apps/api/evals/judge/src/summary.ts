import type { ClaimVerdict } from './verdicts.ts';
import { judgeable, type ExportItem } from './suite.ts';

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
  current_pass: boolean | null;
  cost: number | null;
};

type GradingLike = { reason?: string; metadata?: Record<string, unknown>; componentResults?: GradingLike[] };

export type ResultLike = { vars?: Record<string, unknown>; error?: string | null; gradingResult?: GradingLike | null };

function record(value: unknown): Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

/** Prošel dnešní soudce? Rozhovor: `verdict`, věta: všechna `claims`. `null` = verdikt nemá. */
export function currentPass(item: ExportItem): boolean | null {
  const verdict = record(item.current_verdict);
  if (typeof verdict.verdict === 'string') {
    return verdict.verdict === 'holds';
  }
  if (Array.isArray(verdict.claims)) {
    return verdict.claims.length > 0 && verdict.claims.every((claim) => record(claim).verdict === 'holds');
  }

  return null;
}

export function rows(items: ExportItem[], results: ResultLike[]): Row[] {
  const byId = new Map<string, ResultLike>();
  for (const result of results) {
    if (typeof result.vars?.item_id === 'string') {
      byId.set(result.vars.item_id, result);
    }
  }

  return items.map((item): Row => {
    const base = { id: item.id, case: item.case, kind: item.kind, current_pass: currentPass(item) };
    if (!judgeable(item)) {
      return { ...base, status: 'not_generated', sol_pass: null, sol_verdicts: [], sol_reason: 'není co posoudit', cost: null };
    }
    const result = byId.get(item.id);
    const grading = result?.gradingResult?.componentResults?.[0] ?? result?.gradingResult ?? null;
    const sol = record(grading?.metadata?.sol);
    if (!Array.isArray(sol.verdicts)) {
      return { ...base, status: 'not_judged', sol_pass: null, sol_verdicts: [], sol_reason: grading?.reason ?? result?.error ?? 'soudce nedoběhl', cost: null };
    }
    const verdicts = sol.verdicts as ClaimVerdict[];

    return {
      ...base,
      status: 'judged',
      sol_pass: verdicts.length > 0 && verdicts.every((v) => v.verdict === 'holds'),
      sol_verdicts: verdicts,
      sol_reason: grading?.reason ?? '',
      cost: typeof sol.cost === 'number' ? sol.cost : null,
    };
  });
}

const cell = (text: string) => text.replace(/\|/g, '\\|').replace(/\s+/g, ' ').slice(0, 200);

const label = (pass: boolean | null) => (pass === null ? '–' : pass ? 'platí' : 'neplatí');

const solLabel = (row: Row) => ({ judged: label(row.sol_pass), not_judged: '**neposouzeno**', not_generated: 'bez textu' })[row.status];

export function markdown(list: Row[]): string {
  const judged = list.filter((row) => row.status === 'judged');
  const notJudged = list.filter((row) => row.status === 'not_judged').length;
  const differ = judged.filter((row) => row.current_pass !== null && row.current_pass !== row.sol_pass).length;
  const costs = judged.map((row) => row.cost).filter((cost): cost is number => cost !== null);
  const cost = costs.length === judged.length ? costs.reduce((sum, c) => sum + c, 0).toFixed(6) : 'neznámá';
  const lines = [
    '## Soudce Sol (promptfoo, jen pro srovnání)',
    '',
    `Posouzeno ${judged.length}, **neposouzeno ${notJudged}**, bez textu ${list.length - judged.length - notJudged}. Jinak než dnešní soudce: ${differ}. Útrata OpenAI: ${cost} USD.`,
    'O výsledku běhu rozhoduje dnešní soudce; verdikty Solu se do pass^k nepočítají.',
    '',
    '| Položka | Dnešní soudce | Sol | Důvod Solu |',
    '|---|---|---|---|',
    ...list.map((row) => `| ${cell(row.id)} | ${label(row.current_pass)} | ${solLabel(row)} | ${cell(row.sol_reason)} |`),
  ];

  return `${lines.join('\n')}\n`;
}

/** Shrnutí běhu, ve kterém soudce vůbec nezačal (třeba chybí klíč). */
export function notJudged(reason: string): string {
  return `## Soudce Sol (promptfoo, jen pro srovnání)\n\n**Neposouzeno:** ${reason}. Nic se neposoudilo a nic z toho není úspěch.\n`;
}
