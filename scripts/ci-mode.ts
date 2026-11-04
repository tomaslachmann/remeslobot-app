import { descriptions, isMode, readMode, repository, setMode } from './ci-local/mode.ts';
import { repoRoot } from './shared/repo.ts';

// Přepínač režimu CI (#402): `local` vypne workflow ci.yml na GitHubu, `github` ho zapne.
// Bez argumentu vypíše aktuální režim. Stav workflow je jediný zdroj pravdy (ci-local/mode.ts).
// Použití: node scripts/ci-mode.ts [local|github]
const wanted = process.argv[2];
if (process.argv.length > 3 || (wanted !== undefined && !isMode(wanted))) {
  console.error('Použití: node scripts/ci-mode.ts [local|github]');
  process.exit(2);
}

const repo = await repository(repoRoot(undefined));
if (wanted !== undefined && (await readMode(repo)) !== wanted) await setMode(repo, wanted);
console.log(descriptions[await readMode(repo)]);
