import { readFileSync, writeFileSync } from 'node:fs';
import { evaluate } from 'promptfoo';
import type { ExportDocument } from './exportDocument.ts';
import SolJudge from './SolJudge.ts';
import { buildSuite } from './suite.ts';
import { incompleteRuns, markdown, notJudged, notJudgedReason, report, rows, type ResultLike } from './summary.ts';

/**
 * Ruční posouzení exportu soudcem Sol (#566). Bez klíče nebo exportu nic nevolá, do shrnutí napíše
 * „neposouzeno“ a skončí chybou. Chybou skončí i běh, kde zůstala položka neposouzená, nikdo nic
 * neposoudil nebo je eval neúplný; verdikty „neplatí“ jsou výsledek, ne chyba běhu.
 * Mezipaměť je vypnutá, aby se každé opakování posoudilo znovu a útrata odpovídala (ADR 0045).
 */

type Env = Record<string, string | undefined>;

async function judgeExport(exportPath: string, verdictsPath: string, judge: SolJudge, summaryFile: string | undefined): Promise<number> {
  const document = JSON.parse(readFileSync(exportPath, 'utf8')) as ExportDocument;
  const suite = buildSuite(document, judge);
  // Prázdná sada se do promptfoo neposílá, není co posoudit.
  const results = suite.tests.length === 0 ? [] : (await (await evaluate(suite, { cache: false, maxConcurrency: 4 })).toEvaluateSummary()).results;
  const list = rows(document.items, results as ResultLike[]);
  const incomplete = incompleteRuns(document);
  const spend = judge.spend();
  const output = { format_version: 1, judge: 'gpt-6-sol', openai_cost_usd: spend, incomplete_runs: incomplete, rows: list };
  writeFileSync(verdictsPath, `${JSON.stringify(output, null, 2)}\n`, { mode: 0o600 });
  report(markdown(list, spend, incomplete), summaryFile);

  return notJudgedReason(list, incomplete) === null ? 0 : 1;
}

/** Vrací kód ukončení. `judge` jen pro test s falešným Solem. */
export async function main(argv: string[], env: Env, judge: SolJudge = new SolJudge()): Promise<number> {
  const summaryFile = env.GITHUB_STEP_SUMMARY;
  const stop = (reason: string, spend?: number | null) => {
    report(notJudged(reason, spend), summaryFile);

    return 1;
  };
  const [exportPath, verdictsPath] = argv;
  if (!exportPath) {
    return stop('export posudků chybí (eval neběžel nebo neuložil `*.judgments.json`)');
  }
  if (!verdictsPath) {
    return stop('chybí cesta k souboru verdiktů');
  }
  if (!env.OPENAI_API_KEY) {
    return stop('v GitHubu chybí secret `OPENAI_API_KEY`');
  }
  try {
    return await judgeExport(exportPath, verdictsPath, judge, summaryFile);
  } catch (error) {
    return stop(`soudce spadl (${error instanceof Error ? error.message : String(error)})`, judge.spend());
  }
}
