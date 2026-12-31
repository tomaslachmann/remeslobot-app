import { guardedMain, judgeRows, writeVerdicts, type Env } from '../main.ts';
import Judge from '../Judge.ts';
import { notJudgedReason, report } from '../summary.ts';
import { claimResults, falsePassResult, labelledRows, SMALL_DENOMINATOR } from './falsePass.ts';
import { falsePassMarkdown } from './falsePassReport.ts';
import { readLabelledSet, toExportDocument } from './labelledSet.ts';

/**
 * Běh soudce nad ručně označenou sadou (#567), bez evalů. Klíč a ochrany hlídá stejně
 * jako `main.ts`. Chybou skončí běh s neposouzenou položkou; falešně puštěné položky jsou výsledek, ne chyba.
 */

async function judgeSet(setPath: string, verdictsPath: string, judge: Judge, summaryFile: string | undefined): Promise<number> {
  const items = readLabelledSet(setPath);
  const rows = labelledRows(items, await judgeRows(toExportDocument(items), judge));
  const byClaim = claimResults(rows);
  const result = byClaim ? { by_claim: byClaim } : falsePassResult(rows);
  const reason = notJudgedReason(rows, {});
  const spend = judge.spend();
  writeVerdicts(verdictsPath, judge, spend, { small_denominator_below: SMALL_DENOMINATOR, ...result, rows });
  report(falsePassMarkdown(result, rows, spend, reason), summaryFile);

  return reason === null ? 0 : 1;
}

/** Vrací kód ukončení. `judge` jen pro test s falešným poskytovatelem. */
export function labelledMain(argv: string[], env: Env, judge?: Judge): Promise<number> {
  return guardedMain(argv, env, judge, 'chybí cesta k označené sadě', judgeSet);
}
