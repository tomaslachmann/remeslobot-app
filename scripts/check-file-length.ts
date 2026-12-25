import { ExceptionList } from './shared/exceptions.ts';
import { repoFiles } from './shared/repo-files.ts';
import { repoRoot, report } from './shared/repo.ts';
import { isTypeScriptTest, readRepoFile } from './shared/source-files.ts';

// Délka je signál, ne cíl (CLAUDE.md): nad 300 řádků produkčního kódu (test 500) jen upozorní,
// PR shodí až soubor nad 600 řádků (test 1000). Výjimky s důvodem jsou v file-length-exceptions.json.
// Použití: node scripts/check-file-length.ts [kořen repa]
const repo = repoRoot(process.argv[2]);
// Prochází celé repo (#362): index i nové nesledované soubory, mimo docs/design/, node_modules
// a apps/api/vendor/ (repoFiles).
const exceptions = ExceptionList.load(repo, {
  file: 'scripts/file-length-exceptions.json',
  unusedHint: 'soubor chybí, je vyjmutý nebo pod limitem',
  directories: true,
});
const problems = [...exceptions.errors];
const signals: string[] = [];
// Přípona bez ohledu na velikost písmen, stejně jako v check-typescript-only (Tool.TS je taky TypeScript).
// Šablona Typstu (.typ, #1448) je produkční soubor s produkčními limity i ve složce tests/.
const source = /\.(php|tsx?|mts|cts|typ)$/i;

// PHP test je cokoli ve složce tests/ v kořeni aplikace nebo balíčku (apps/api/tests/, packages/x/tests/).
function isTest(path: string): boolean {
  if (/\.php$/i.test(path)) return /^(apps|packages)\/[^/]+\/tests\//.test(path);
  return isTypeScriptTest(path);
}

for (const path of repoFiles(repo, { untracked: true })) {
  if (!source.test(path)) continue;
  const content = readRepoFile(repo, path);
  if (content === null) continue;
  const lines = content === '' ? 0 : content.split('\n').length - (content.endsWith('\n') ? 1 : 0);
  const [signal, limit] = isTest(path) ? [500, 1000] : [300, 600];
  if (lines > limit && !exceptions.covers(path)) problems.push(`${path}: ${lines} řádků (limit ${limit})`);
  else if (lines > signal && lines <= limit) signals.push(`${path}: ${lines} řádků`);
}
if (signals.length) {
  console.log(`Upozornění, PR neshodí: ${signals.length} souborů je delších než signál (300, test 500). Má každý pořád jednu odpovědnost?`);
  for (const line of signals) console.log(`  ${line}`);
}
problems.push(...exceptions.unusedErrors());
report(problems, 'Délka souborů vyhovuje.');
