import { basename } from 'node:path';
import { readLabelledSet } from '../labelled/labelledSet.ts';
import { incompleteRuns, notJudgedReason, report } from '../summary.ts';
import { assertSameRun, byJudge, compareClaims, labelsOf } from './compare.ts';
import { judgeBlock, READING, SUMMARY_HEADER, summaryRow, usd } from './report.ts';
import { readRun, type RunFiles } from './runFiles.ts';
import { judgeSpend } from './spend.ts';

/**
 * Srovnání starého soudce a Solu nad exportem jednoho běhu (#568), bez klíče a bez volání modelu.
 * Běh nedokončený, zastavený rozpočtem nebo s neposouzenou položkou dostane výstrahu a kód 1.
 *
 * TODO(#569): smazat s celou složkou, viz `run.ts`.
 */

/** Proč výsledek není celý. */
function incompleteReason({ document, sol, report: suite }: RunFiles): string | null {
  const reasons = [
    notJudgedReason(sol.rows, incompleteRuns(document)),
    typeof suite.stopped === 'string' ? `sada se zastavila: ${suite.stopped}` : null,
    suite.interrupted ? 'běh přerušil rozpočet' : null,
  ].filter((reason) => reason !== null);

  return reasons.length === 0 ? null : reasons.join('; ');
}

export function comparisonMarkdown(run: RunFiles, labelledPath: string): { text: string; complete: boolean } {
  assertSameRun(run.document.items, run.sol.rows);
  const claims = compareClaims(run.document.items, run.sol.rows, labelsOf(readLabelledSet(labelledPath)));
  const { results, orphans } = byJudge(run.document.items, run.sol.rows, claims);
  const spend = judgeSpend(run.modelCalls);
  const reason = incompleteReason(run);
  const incomplete = reason !== null || orphans.length > 0 || claims.some((claim) => claim.state === 'not_compared');
  const lines = [
    `## Srovnání soudců nad jedním exportem, běh ${run.name} (#568)`,
    '',
    ...(incomplete ? [`**Srovnání není úplné:** ${reason ?? 'některá tvrzení nejdou porovnat'}. Nic z toho není shoda.`, ''] : []),
    `Oba soudci četli týž export. Sol: \`${run.sol.judge}\`. ${READING}`,
    '',
    ...SUMMARY_HEADER,
    ...results.map((result) => summaryRow(result, spend.get(result.judge.name))),
    '',
    `Útrata: OpenAI ${run.sol.openai_cost_usd === null ? 'neznámá' : `${run.sol.openai_cost_usd.toFixed(6)} USD`}; Anthropic celý běh včetně Báry ${usd(typeof run.report.spent_microusd === 'number' ? run.report.spent_microusd : null)}.`,
    '',
    ...(orphans.length === 0 ? [] : [`**Položky bez známého starého soudce: ${orphans.length}.**`, '']),
    ...results.flatMap(judgeBlock),
  ];

  return { text: `${lines.join('\n').trimEnd()}\n`, complete: !incomplete };
}

/** `<složka běhu> <označená sada>`. Vrací kód ukončení. */
export function comparisonMain(argv: string[], summaryFile?: string): number {
  const [directory, labelledPath] = argv;
  try {
    if (!directory || !labelledPath) {
      throw new Error('chybí složka běhu nebo označená sada');
    }
    const { text, complete } = comparisonMarkdown(readRun(directory, basename(directory)), labelledPath);
    report(text, summaryFile);

    return complete ? 0 : 1;
  } catch (error) {
    report(`**Srovnání nejde udělat:** ${error instanceof Error ? error.message : String(error)}. Nic z toho není shoda.\n`, summaryFile);

    return 1;
  }
}
