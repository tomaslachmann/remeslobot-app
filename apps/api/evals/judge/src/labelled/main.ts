import { guardedMain, judgeRows, writeVerdicts, type Env } from '../main.ts';
import SolJudge from '../SolJudge.ts';
import { notJudgedReason, report } from '../summary.ts';
import { falsePassResult, labelledRows, SMALL_DENOMINATOR } from './falsePass.ts';
import { falsePassMarkdown } from './falsePassReport.ts';
import { readLabelledSet, toExportDocument } from './labelledSet.ts';

/**
 * Běh Solu nad ručně označenou sadou (#567), bez evalů a bez Anthropicu. Klíč a ochrany hlídá stejně
 * jako `main.ts`. Chybou skončí běh s neposouzenou položkou; falešně puštěné položky jsou výsledek, ne chyba.
 */

async function judgeSet(setPath: string, verdictsPath: string, judge: SolJudge, summaryFile: string | undefined): Promise<number> {
  const items = readLabelledSet(setPath);
  const rows = labelledRows(items, await judgeRows(toExportDocument(items), judge));
  const result = falsePassResult(rows);
  const reason = notJudgedReason(rows, {});
  const spend = judge.spend();
  writeVerdicts(verdictsPath, { format_version: 1, judge: 'gpt-6-sol', openai_cost_usd: spend, small_denominator_below: SMALL_DENOMINATOR, ...result, rows });
  report(falsePassMarkdown(result, rows, spend, reason), summaryFile);

  return reason === null ? 0 : 1;
}

/** Vrací kód ukončení. `judge` jen pro test s falešným Solem. */
export function labelledMain(argv: string[], env: Env, judge: SolJudge = new SolJudge()): Promise<number> {
  return guardedMain(argv, env, judge, 'chybí cesta k označené sadě', judgeSet);
}
