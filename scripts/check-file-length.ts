import { lstatSync, readFileSync, type Stats } from 'node:fs';
import { resolve } from 'node:path';
import { ExceptionList } from './shared/exceptions.ts';
import { gitFiles, repoRoot, report } from './shared/repo.ts';

// Produkční kód nejvýš 300 řádků, test nejvýš 500 (CLAUDE.md). Výjimky s důvodem jsou
// v file-length-exceptions.json.
// Použití: node scripts/check-file-length.ts [kořen repa]
const repo = repoRoot(process.argv[2]);
// Migrace a konfigurace Laravelu mají vlastní strukturu; schema.ts generuje OpenAPI.
const excluded = [/^apps\/api\/database\/migrations\//, /^apps\/api\/config\//, /^packages\/contracts\/src\/schema\.ts$/];
const exceptions = ExceptionList.load(repo, {
  file: 'scripts/file-length-exceptions.json',
  unusedHint: 'soubor chybí, je vyjmutý nebo pod limitem',
});
const problems = [...exceptions.errors];
// Kód aplikací a balíčků, kontroly repa a nástroje v docs/fable/ (#340).
const checkedFolders = ['apps', 'packages', 'scripts', 'docs/fable'];

function isTest(path: string): boolean {
  if (path.endsWith('.php')) return path.startsWith('apps/api/tests/');
  return /(^|\/)__tests__\//.test(path) || /\.(test|spec)\.[cm]?tsx?$/.test(path);
}

for (const path of gitFiles(repo, ['--cached', '--others', '--exclude-standard', '--', ...checkedFolders])) {
  if (!/\.(php|tsx?|mts|cts)$/.test(path) || excluded.some((pattern) => pattern.test(path))) continue;
  let stat: Stats;
  try {
    stat = lstatSync(resolve(repo, path));
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'ENOENT') continue;
    throw error;
  }
  if (!stat.isFile()) continue;
  const content = readFileSync(resolve(repo, path), 'utf8');
  const lines = content === '' ? 0 : content.split('\n').length - (content.endsWith('\n') ? 1 : 0);
  const limit = isTest(path) ? 500 : 300;
  if (lines > limit && !exceptions.covers(path)) problems.push(`${path}: ${lines} řádků (limit ${limit})`);
}
problems.push(...exceptions.unusedErrors());
report(problems, 'Délka souborů vyhovuje.');
