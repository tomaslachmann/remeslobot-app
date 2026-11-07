import { appendFileSync, readFileSync, writeFileSync } from 'node:fs';
import { evaluate } from 'promptfoo';
import SolJudge from './SolJudge.ts';
import { buildSuite, type ExportDocument } from './suite.ts';
import { markdown, notJudged, rows, type ResultLike } from './summary.ts';

/**
 * Ruční posouzení exportu soudcem Sol (#566): `node src/run.ts <export.judgments.json> <verdikty.json>`.
 * Bez klíče nic nevolá, do shrnutí napíše „neposouzeno“ a skončí chybou. Když některá položka
 * zůstane neposouzená, skončí chybou taky; verdikty „neplatí“ jsou výsledek, ne chyba běhu.
 * Mezipaměť je vypnutá, aby se každé opakování posoudilo znovu a útrata odpovídala (ADR 0045).
 */

const summaryFile = process.env.GITHUB_STEP_SUMMARY;

function report(text: string): void {
  process.stdout.write(text);
  if (summaryFile) {
    appendFileSync(summaryFile, `\n${text}`);
  }
}

async function main(): Promise<number> {
  const [exportPath, verdictsPath] = process.argv.slice(2);
  if (!exportPath || !verdictsPath) {
    report(notJudged('chybí cesta k exportu nebo k souboru verdiktů'));

    return 1;
  }
  if (!process.env.OPENAI_API_KEY) {
    report(notJudged('v GitHubu chybí secret `OPENAI_API_KEY`'));

    return 1;
  }
  const document = JSON.parse(readFileSync(exportPath, 'utf8')) as ExportDocument;
  const result = await evaluate(buildSuite(document, new SolJudge()), { cache: false, maxConcurrency: 4 });
  const summary = await result.toEvaluateSummary();
  const list = rows(document.items, summary.results as ResultLike[]);
  writeFileSync(verdictsPath, `${JSON.stringify({ format_version: 1, judge: 'gpt-6-sol', rows: list }, null, 2)}\n`, { mode: 0o600 });
  report(markdown(list));

  return list.some((row) => row.status === 'not_judged') ? 1 : 0;
}

process.exitCode = await main().catch((error: unknown) => {
  report(notJudged(`soudce spadl (${error instanceof Error ? error.message : String(error)})`));

  return 1;
});
