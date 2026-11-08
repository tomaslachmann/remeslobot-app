import { readFileSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';
import { evaluate } from 'promptfoo';
import type { ExportDocument } from './exportDocument.ts';
import SolJudge, { MODEL } from './SolJudge.ts';
import { buildSuite } from './suite.ts';
import { incompleteRuns, markdown, notJudged, notJudgedReason, report, rows, type ResultLike, type Row } from './summary.ts';

/**
 * Ruční posouzení exportu soudcem Sol (#566). Bez klíče, ochran klíče nebo exportu nic nevolá, do shrnutí napíše
 * „neposouzeno“ a skončí chybou. Chybou skončí i běh, kde zůstala položka neposouzená, nikdo nic
 * neposoudil nebo je eval neúplný; verdikty „neplatí“ jsou výsledek, ne chyba běhu.
 * Mezipaměť je vypnutá, aby se každé opakování posoudilo znovu a útrata odpovídala (ADR 0045).
 */

export type Env = Record<string, string | undefined>;

/** Bez nich promptfoo klíč pošle i bez ověření certifikátu a text exportu vykreslí jako šablonu (ADR 0045). */
const KEY_GUARDS = { PROMPTFOO_INSECURE_SSL: 'false', PROMPTFOO_DISABLE_TEMPLATING: 'true' };

/** Posudky Solu k položkám dokumentu. Prázdná sada se do promptfoo neposílá, není co posoudit. Zápis do databáze promptfoo je podklad pro prohlížeč (#717). */
export async function judgeRows(document: ExportDocument, judge: SolJudge): Promise<Row[]> {
  const suite = buildSuite(document, judge);
  const results = suite.tests.length === 0 ? [] : (await (await evaluate({ ...suite, writeLatestResults: true }, { cache: false, maxConcurrency: 4 })).toEvaluateSummary()).results;

  return rows(document.items, results as ResultLike[]);
}

/** Verdikty do artefaktu. Hlavička je jediná: kterým soudcem a za kolik se měřilo (ADR 0045). */
export function writeVerdicts(path: string, spend: number | null, rest: object): void {
  const output = { format_version: 1, judge: MODEL, openai_cost_usd: spend, ...rest };
  writeFileSync(path, `${JSON.stringify(output, null, 2)}\n`, { mode: 0o600 });
}

async function judgeExport(exportPath: string, verdictsPath: string, judge: SolJudge, summaryFile: string | undefined): Promise<number> {
  const document = JSON.parse(readFileSync(exportPath, 'utf8')) as ExportDocument;
  const list = await judgeRows(document, judge);
  const incomplete = incompleteRuns(document);
  const spend = judge.spend();
  // `export_file`: `evals:conclude` podle něj pozná, že verdikty patří k tomuto běhu (#569).
  writeVerdicts(verdictsPath, spend, { export_file: basename(exportPath), incomplete_runs: incomplete, rows: list });
  report(markdown(list, spend, incomplete), summaryFile);

  return notJudgedReason(list, incomplete) === null ? 0 : 1;
}

type JudgeInput = (inputPath: string, verdictsPath: string, judge: SolJudge, summaryFile: string | undefined) => Promise<number>;

/** Společné pojistky každého běhu: vstup, klíč, ochrany klíče a „neposouzeno“ místo pádu. Vrací kód ukončení. */
export async function guardedMain(argv: string[], env: Env, judge: SolJudge, missingInput: string, judgeInput: JudgeInput): Promise<number> {
  const summaryFile = env.GITHUB_STEP_SUMMARY;
  const stop = (reason: string, spend?: number | null) => {
    report(notJudged(reason, spend), summaryFile);

    return 1;
  };
  const [inputPath, verdictsPath] = argv;
  if (!inputPath) {
    return stop(missingInput);
  }
  if (!verdictsPath) {
    return stop('chybí cesta k souboru verdiktů');
  }
  if (!env.OPENAI_API_KEY) {
    return stop('v GitHubu chybí secret `OPENAI_API_KEY`');
  }
  const unguarded = Object.entries(KEY_GUARDS).filter(([name, value]) => env[name] !== value).map(([name, value]) => `${name}=${value}`);
  if (unguarded.length > 0) {
    return stop(`promptfoo nemá ochranu klíče, chybí ${unguarded.join(', ')}`);
  }
  try {
    return await judgeInput(inputPath, verdictsPath, judge, summaryFile);
  } catch (error) {
    return stop(`soudce spadl (${error instanceof Error ? error.message : String(error)})`, judge.spend());
  }
}

/** Vrací kód ukončení. `judge` jen pro test s falešným Solem. */
export function main(argv: string[], env: Env, judge: SolJudge = new SolJudge()): Promise<number> {
  return guardedMain(argv, env, judge, 'export posudků chybí (eval neběžel nebo neuložil `*.judgments.json`)', judgeExport);
}
