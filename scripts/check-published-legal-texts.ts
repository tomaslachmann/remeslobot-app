import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { repoRoot, report } from './shared/repo.ts';

// Vydaná znění právních dokumentů (#176) se nemění ani nemažou: do záznamu otisků se vůči
// základní větvi jen přidává. Test v apps/api hlídá, že záznam sedí se soubory; tady se
// hlídá, že záznam sám nikdo neupravil, aby změněné znění prošlo.
// Moje rozhodnutí (implementace): „vydané“ znamená zapsané v základní větvi (main), takže
// rozpracovanou verzi v PR jde ještě opravit.
// Použití: node scripts/check-published-legal-texts.ts <základní revize> [kořen repa]
const RECORD = 'apps/api/app/Domain/Users/LegalDocuments/published.json';

const [base, rootArg] = process.argv.slice(2);
const repo = repoRoot(rootArg);

if (!base) {
  console.error('Chybí základní revize (první argument).');
  process.exit(1);
}
if (/^0+$/.test(base)) {
  console.log('Základní revize není (nová větev), není s čím porovnat.');
  process.exit(0);
}

function parse(text: string, where: string): Record<string, unknown> {
  const record: unknown = JSON.parse(text);
  if (!record || Array.isArray(record) || typeof record !== 'object') throw new Error(`${where}: očekáván objekt cest a otisků`);
  return record as Record<string, unknown>;
}

let published: Record<string, unknown>;
try {
  execFileSync('git', ['cat-file', '-e', `${base}^{commit}`], { cwd: repo, stdio: 'ignore' });
} catch {
  console.error(`Revize ${base} v repu není; v CI je potřeba checkout s historií (fetch-depth: 0).`);
  process.exit(1);
}
try {
  published = parse(execFileSync('git', ['show', `${base}:${RECORD}`], { cwd: repo, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }), base);
} catch (error) {
  // Chyba gitu (záznam v revizi není) má návratový kód; chyba parsování ne.
  if ((error as { status?: unknown }).status === undefined) throw error;
  console.log(`V ${base} záznam vydaných znění ještě není, není co hlídat.`);
  process.exit(0);
}

let current: Record<string, unknown>;
try {
  current = parse(readFileSync(resolve(repo, RECORD), 'utf8'), RECORD);
} catch (error) {
  current = {};
  if ((error as NodeJS.ErrnoException).code !== 'ENOENT') throw error;
}

const problems: string[] = [];
for (const [path, hash] of Object.entries(published)) {
  if (!(path in current)) {
    problems.push(`${path}: vydané znění zmizelo ze záznamu; stará znění musí zůstat.`);
  } else if (current[path] !== hash) {
    problems.push(`${path}: otisk vydaného znění se změnil; změna textu je nová verze.`);
  }
}
report(problems, 'Vydaná znění se nezměnila.');
