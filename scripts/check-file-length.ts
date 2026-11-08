import { ExceptionList } from './shared/exceptions.ts';
import { repoFiles } from './shared/repo-files.ts';
import { repoRoot, report } from './shared/repo.ts';
import { isTypeScriptTest, readRepoFile } from './shared/source-files.ts';

// Produkční kód nejvýš 300 řádků, test nejvýš 500 (CLAUDE.md). Výjimky s důvodem jsou
// v file-length-exceptions.json.
// Použití: node scripts/check-file-length.ts [kořen repa]
const repo = repoRoot(process.argv[2]);
// Prochází celé repo (#362): index i nové nesledované soubory. Mimo docs/design/, node_modules
// a apps/api/vendor/ (repoFiles) se vyřazují jen migrace a konfigurace Laravelu, které mají
// vlastní strukturu, a schema.ts, který generuje OpenAPI.
const excluded = [/^apps\/api\/database\/migrations\//, /^apps\/api\/config\//, /^packages\/contracts\/src\/schema\.ts$/];
const exceptions = ExceptionList.load(repo, {
  file: 'scripts/file-length-exceptions.json',
  unusedHint: 'soubor chybí, je vyjmutý nebo pod limitem',
});
const problems = [...exceptions.errors];
// Přípona bez ohledu na velikost písmen, stejně jako v check-typescript-only (Tool.TS je taky TypeScript).
const source = /\.(php|tsx?|mts|cts)$/i;

// PHP test je cokoli ve složce tests/ v kořeni aplikace nebo balíčku (apps/api/tests/, packages/x/tests/).
function isTest(path: string): boolean {
  if (/\.php$/i.test(path)) return /^(apps|packages)\/[^/]+\/tests\//.test(path);
  return isTypeScriptTest(path);
}

for (const path of repoFiles(repo, { untracked: true, excluded })) {
  if (!source.test(path)) continue;
  const content = readRepoFile(repo, path);
  if (content === null) continue;
  const lines = content === '' ? 0 : content.split('\n').length - (content.endsWith('\n') ? 1 : 0);
  const limit = isTest(path) ? 500 : 300;
  if (lines > limit && !exceptions.covers(path)) problems.push(`${path}: ${lines} řádků (limit ${limit})`);
}
problems.push(...exceptions.unusedErrors());
report(problems, 'Délka souborů vyhovuje.');
