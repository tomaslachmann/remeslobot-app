import type { FalsePassResult, LabelledRow, SolOutcome } from '../falsePass.ts';
import type { EvidenceVariant } from './variants/EvidenceVariant.ts';

/** Výsledek srovnání soudce s důkazy a bez nich nad označenou sadou (#601). */

/** `openai_cost_usd` je `null`, když aspoň jedna odpověď cenu nenesla, tedy i u varianty po ní: soudce neznámou cenu nezapomíná. */
export type VariantRun = Pick<EvidenceVariant, 'name' | 'label'> & { openai_cost_usd: number | null; result: FalsePassResult; rows: LabelledRow[] };

/** Rozdíl dvou částek; s neznámou částkou je neznámý i rozdíl. */
export function difference(from: number | null, to: number | null): number | null {
  return from === null || to === null ? null : to - from;
}

export type ChangedVerdict = Pick<LabelledRow, 'id' | 'kind' | 'case' | 'human_label'> & { before: SolOutcome; after: SolOutcome };

/** `compared` = položky posouzené v obou bězích; neposouzená položka není změna verdiktu. */
export type VerdictChanges = { compared: number; not_compared: number; changed: ChangedVerdict[] };

export function changedVerdicts(before: LabelledRow[], after: LabelledRow[]): VerdictChanges {
  const afterById = new Map(after.map((row) => [row.id, row]));
  const judged = before.filter((row) => row.outcome !== 'not_judged' && afterById.get(row.id)?.outcome !== 'not_judged');
  const changed = judged
    .filter((row) => afterById.get(row.id)!.outcome !== row.outcome)
    .map(({ id, kind, case: name, human_label, outcome }) => ({ id, kind, case: name, human_label, before: outcome, after: afterById.get(id)!.outcome }));

  return { compared: judged.length, not_compared: before.length - judged.length, changed };
}
