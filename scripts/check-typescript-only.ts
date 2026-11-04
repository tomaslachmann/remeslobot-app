import { ExceptionList, requireReason, type ReasonRule } from './shared/exceptions.ts';
import { repoFiles } from './shared/repo-files.ts';
import { repoRoot, report } from './shared/repo.ts';

// Mimo PHP se píše jen TypeScript (#203): soubor .js, .mjs, .cjs nebo .jsx v repu shodí build.
// Bere jen soubory v gitu (index), ne nesledované soubory na disku.
// Nutné výjimky (konfigurace nástroje, který TypeScript neumí) jsou v
// typescript-only-exceptions.json s důvodem a odkazem na dokumentaci nástroje.
// Použití: node scripts/check-typescript-only.ts [kořen repa]
const repo = repoRoot(process.argv[2]);
// Přípona bez ohledu na velikost písmen (Upper.JS je taky JavaScript).
const javascript = /\.[cm]?jsx?$/i;

const requireDocsLink: ReasonRule = (reason) =>
  requireReason(reason) ?? (/https:\/\/\S/.test(reason) ? null : 'nemá odkaz na dokumentaci');

const exceptions = ExceptionList.load(repo, {
  file: 'scripts/typescript-only-exceptions.json',
  unusedHint: 'soubor v gitu není, není JavaScript nebo je vyjmutý',
  rule: requireDocsLink,
});
const problems = [...exceptions.errors];

// docs/design/, node_modules a apps/api/vendor/ vyřazuje repoFiles.
for (const path of repoFiles(repo, { untracked: false })) {
  if (!javascript.test(path)) continue;
  if (!exceptions.covers(path)) problems.push(`${path}: JavaScript mimo docs/design/; přepiš ho do TypeScriptu.`);
}
problems.push(...exceptions.unusedErrors());
report(problems, 'Mimo docs/design/ je jen TypeScript.');
