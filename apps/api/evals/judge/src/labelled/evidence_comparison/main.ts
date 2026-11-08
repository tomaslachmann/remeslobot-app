import { guardedMain, judgeRows, writeVerdicts, type Env } from '../../main.ts';
import SolJudge from '../../SolJudge.ts';
import { notJudged, notJudgedReason, report } from '../../summary.ts';
import { falsePassResult, labelledRows, SMALL_DENOMINATOR } from '../falsePass.ts';
import { readLabelledSet, toExportDocument, type LabelledItem } from '../labelledSet.ts';
import { changedVerdicts, difference, type VariantRun } from './comparison.ts';
import { comparisonMarkdown } from './comparisonReport.ts';
import type { EvidenceVariant } from './variants/EvidenceVariant.ts';
import { EVIDENCE_VARIANTS } from './variants/registry.ts';

/**
 * Srovnání soudce s důkazy a bez nich nad označenou sadou (#601). Klíč a ochrany hlídá `guardedMain`.
 * Sada, kde některá položka důkazy nemá, by srovnávala nesrovnatelné: chyba ještě před útratou.
 */

async function judgeVariant(variant: EvidenceVariant, items: LabelledItem[], judge: SolJudge): Promise<VariantRun> {
  const variantItems = variant.items(items);
  const spentBefore = judge.spend();
  const rows = labelledRows(variantItems, await judgeRows(toExportDocument(variantItems), judge));

  return { name: variant.name, label: variant.label, openai_cost_usd: difference(spentBefore, judge.spend()), result: falsePassResult(rows), rows };
}

async function compareSet(setPath: string, verdictsPath: string, judge: SolJudge, summaryFile: string | undefined): Promise<number> {
  const items = readLabelledSet(setPath);
  const missing = items.filter((item) => item.evidence === undefined);
  if (missing.length > 0) {
    report(notJudged(`${missing.length} položek sady nemá důkazy, srovnání nemá smysl (např. ${missing[0]!.id})`), summaryFile);

    return 1;
  }
  // Postupně, ne souběžně: poslední běh je ten, který ukáže `promptfoo export eval latest`.
  const runs: VariantRun[] = [];
  for (const variant of EVIDENCE_VARIANTS) {
    runs.push(await judgeVariant(variant, items, judge));
  }
  const [before, after] = [runs[0]!, runs.at(-1)!];
  const changes = changedVerdicts(before.rows, after.rows);
  const reason = notJudgedReason(runs.flatMap((run) => run.rows), {});
  const spend = judge.spend();
  writeVerdicts(verdictsPath, spend, { small_denominator_below: SMALL_DENOMINATOR, spend_difference_usd: difference(before.openai_cost_usd, after.openai_cost_usd), variants: runs, changes });
  report(comparisonMarkdown(runs, changes, spend, reason), summaryFile);

  return reason === null ? 0 : 1;
}

/** Vrací kód ukončení. `judge` jen pro test s falešným Solem. */
export function evidenceComparisonMain(argv: string[], env: Env, judge: SolJudge = new SolJudge()): Promise<number> {
  return guardedMain(argv, env, judge, 'chybí cesta k označené sadě s důkazy', compareSet);
}
