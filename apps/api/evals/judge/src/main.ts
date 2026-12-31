import { readFileSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';
import { evaluate } from 'promptfoo';
import type { ExportDocument } from './exportDocument.ts';
import Judge from './Judge.ts';
import { judgeSettings } from './settings.ts';
import { buildSuite } from './suite.ts';
import { incompleteRuns, markdown, notJudged, notJudgedReason, nothingToJudge, nothingToJudgeText, report, rows, type ResultLike, type Row } from './summary.ts';

/**
 * Ruční posouzení exportu soudcem (#566, #1097). Bez klíče zvoleného dodavatele, ochran klíče nebo exportu nic nevolá, do shrnutí napíše
 * „neposouzeno“ a skončí chybou. Chybou skončí i běh, kde zůstala položka neposouzená, nikdo nic
 * neposoudil nebo je eval neúplný; úplný eval bez položek pro soudce je úspěch, verdikty „neplatí“ jsou výsledek, ne chyba běhu.
 * Mezipaměť je vypnutá, aby se každé opakování posoudilo znovu a útrata odpovídala (ADR 0045).
 */

export type Env = Record<string, string | undefined>;

/** Bez nich promptfoo klíč pošle i bez ověření certifikátu a text exportu vykreslí jako šablonu (ADR 0045). */
const KEY_GUARDS = { PROMPTFOO_INSECURE_SSL: 'false', PROMPTFOO_DISABLE_TEMPLATING: 'true' };

/** Posudky soudce k položkám dokumentu. Prázdná sada se do promptfoo neposílá, není co posoudit. Zápis do databáze promptfoo je podklad pro prohlížeč (#717). */
export async function judgeRows(document: ExportDocument, judge: Judge): Promise<Row[]> {
  const suite = buildSuite(document, judge);
  const results = suite.tests.length === 0 ? [] : (await (await evaluate({ ...suite, writeLatestResults: true }, { cache: false, maxConcurrency: 4 })).toEvaluateSummary()).results;

  return rows(document.items, results as ResultLike[]);
}

/**
 * Verdikty do artefaktu. Hlavička je jediná: kterým soudcem a za kolik se měřilo (ADR 0045). `openai_cost_usd` a řádky
 * `sol_*` jsou pojmenování formátu 1, které čte `evals:conclude`; po přechodu na Anthropic nesou útratu a verdikty
 * zvoleného soudce, `provider` říká čí.
 * TODO(#124): přejmenovat `openai_cost_usd` a `sol_*` na neutrální názvy spolu s `evals:conclude` (format_version 2),
 * protože po přechodu na Anthropic zavádějí.
 */
export function writeVerdicts(path: string, judge: Judge, spend: number | null, rest: object): void {
  const output = { format_version: 1, judge: judge.settings.model, provider: judge.settings.provider.name, openai_cost_usd: spend, ...rest };
  writeFileSync(path, `${JSON.stringify(output, null, 2)}\n`, { mode: 0o600 });
}

async function judgeExport(exportPath: string, verdictsPath: string, judge: Judge, summaryFile: string | undefined): Promise<number> {
  const document = JSON.parse(readFileSync(exportPath, 'utf8')) as ExportDocument;
  const list = await judgeRows(document, judge);
  const incomplete = incompleteRuns(document);
  const spend = judge.spend();
  // `export_file`: `evals:conclude` podle něj pozná, že verdikty patří k tomuto běhu (#569).
  writeVerdicts(verdictsPath, judge, spend, { export_file: basename(exportPath), incomplete_runs: incomplete, rows: list });
  if (nothingToJudge(document)) {
    report(nothingToJudgeText, summaryFile);

    return 0;
  }
  report(markdown(list, spend, incomplete), summaryFile);

  return notJudgedReason(list, incomplete) === null ? 0 : 1;
}

type JudgeInput = (inputPath: string, verdictsPath: string, judge: Judge, summaryFile: string | undefined) => Promise<number>;

const SETTINGS_FAILED = 'neplatné nastavení soudce';

/** Společné pojistky každého běhu: vstup, nastavení, klíč, ochrany klíče a „neposouzeno“ místo pádu. Vrací kód ukončení. `given` jen pro test s falešným poskytovatelem. */
export async function guardedMain(argv: string[], env: Env, given: Judge | undefined, missingInput: string, judgeInput: JudgeInput): Promise<number> {
  const summaryFile = env.GITHUB_STEP_SUMMARY;
  const stop = (reason: string, judge?: Judge) => {
    report(notJudged(reason, judge?.spend()), summaryFile);
    if (judge) {
      report(`${judge.summaryLine()}\n`, summaryFile);
    }

    return 1;
  };
  const [inputPath, verdictsPath] = argv;
  if (!inputPath) {
    return stop(missingInput);
  }
  if (!verdictsPath) {
    return stop('chybí cesta k souboru verdiktů');
  }
  let judge: Judge;
  try {
    judge = given ?? new Judge(judgeSettings(env));
  } catch (error) {
    return stop(`${SETTINGS_FAILED} (${error instanceof Error ? error.message : String(error)})`);
  }
  const { keyVariable } = judge.settings.provider;
  if (!env[keyVariable]) {
    return stop(`v GitHubu chybí secret \`${keyVariable}\``);
  }
  const unguarded = Object.entries(KEY_GUARDS).filter(([name, value]) => env[name] !== value).map(([name, value]) => `${name}=${value}`);
  if (unguarded.length > 0) {
    return stop(`promptfoo nemá ochranu klíče, chybí ${unguarded.join(', ')}`);
  }
  try {
    const code = await judgeInput(inputPath, verdictsPath, judge, summaryFile);
    report(`${judge.summaryLine()}\n`, summaryFile);

    return code;
  } catch (error) {
    return stop(`soudce spadl (${error instanceof Error ? error.message : String(error)})`, judge);
  }
}

/** Vrací kód ukončení. `judge` jen pro test s falešným poskytovatelem. */
export function main(argv: string[], env: Env, judge?: Judge): Promise<number> {
  return guardedMain(argv, env, judge, 'export posudků chybí (eval neběžel nebo neuložil `*.judgments.json`)', judgeExport);
}
