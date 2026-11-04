import { chmodSync, existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { TestContext } from 'node:test';

export const FAKE_REPO = 'owner/repo';

// Falešné `gh` pro testy lokálního CI, bez sítě. Stav workflow drží v souboru; `nextState`
// ho přepne po prvním přečtení (přepnutí režimu během běhu). `pr` je odpověď `gh pr view`,
// `nextPr` odpověď od druhého volání (GitHub mezitím přepočítal merge commit).
// Každé volání zapíše do logu `calls`.
export function fakeGh(t: TestContext, options: { state: string; nextState?: string; pr?: object; nextPr?: object }) {
  const directory = mkdtempSync(join(tmpdir(), 'fake-gh-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const file = (name: string): string => join(directory, name);
  writeFileSync(file('state'), options.state);
  if (options.nextState !== undefined) writeFileSync(file('next'), options.nextState);
  writeFileSync(file('pr.json'), JSON.stringify(options.pr ?? {}));
  if (options.nextPr !== undefined) writeFileSync(file('next-pr.json'), JSON.stringify(options.nextPr));
  writeFileSync(
    file('gh'),
    `#!/bin/bash
echo "$*" >> '${file('calls')}'
case "$*" in
  "repo view --json nameWithOwner --jq .nameWithOwner") echo '${FAKE_REPO}' ;;
  "api repos/${FAKE_REPO}/actions/workflows/ci.yml --jq .state")
    cat '${file('state')}'
    if [ -f '${file('next')}' ]; then mv '${file('next')}' '${file('state')}'; fi ;;
  "workflow disable ci.yml --repo ${FAKE_REPO}") printf disabled_manually > '${file('state')}' ;;
  "workflow enable ci.yml --repo ${FAKE_REPO}") printf active > '${file('state')}' ;;
  "pr view "*)
    cat '${file('pr.json')}'
    if [ -f '${file('next-pr.json')}' ]; then mv '${file('next-pr.json')}' '${file('pr.json')}'; fi ;;
  "api --method POST repos/${FAKE_REPO}/statuses/"*) echo '{}' ;;
  *) echo "nečekané volání gh: $*" >&2; exit 1 ;;
esac
`,
  );
  chmodSync(file('gh'), 0o755);
  const path = `${directory}:${process.env.PATH}`;
  return {
    path,
    state: (): string => readFileSync(file('state'), 'utf8'),
    calls: (): string[] => (existsSync(file('calls')) ? readFileSync(file('calls'), 'utf8').trim().split('\n') : []),
    // Pro testy, které volají moduly v témže procesu: PATH s falešným gh do konce testu.
    install(): void {
      const original = process.env.PATH;
      process.env.PATH = path;
      t.after(() => {
        process.env.PATH = original;
      });
    },
  };
}
