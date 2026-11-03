import { execFileSync } from 'node:child_process';

// Cesty, které žádná kontrola souborů repa nebere: docs/design/ je export designu, jen reference
// (rozhodnutí zakladatele 3. 11. 2026); node_modules a vendor Composeru (apps/api/vendor/) jsou
// cizí kód; jiná složka vendor ne.
const foreignCode = [/^docs\/design\//, /(^|\/)node_modules\//, /^apps\/api\/vendor\//];

type Options = {
  // Brát i nové nesledované soubory (bez ignorovaných podle .gitignore), nejen index gitu.
  untracked: boolean;
  // Ukotvené vzory cest, které daná kontrola navíc vyřazuje.
  excluded?: RegExp[];
};

// Soubory celého repa podle gitu (bez duplicit) mimo cizí kód a vyřazené cesty kontroly.
export function repoFiles(repo: string, { untracked, excluded = [] }: Options): string[] {
  const args = untracked ? ['--cached', '--others', '--exclude-standard'] : ['--cached'];
  const output = execFileSync('git', ['ls-files', '-z', ...args], { cwd: repo, encoding: 'utf8' });
  const skipped = [...foreignCode, ...excluded];
  return [...new Set(output.split('\0'))].filter((path) => path && !skipped.some((pattern) => pattern.test(path)));
}
