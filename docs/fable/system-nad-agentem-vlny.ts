#!/usr/bin/env node
// Vlny a kritické cesty z jediné tabulky závislostí (system-nad-agentem-blokovano.tsv).
// Použití: node docs/fable/system-nad-agentem-vlny.ts [--check] [cíl …]
//   cíl    číslo issue nebo N-ticket; výchozí 45 61 30 82 N11
//   --check  ověří přes `gh`, že každé číslo issue v tabulce je otevřené a každé v řádku `closed` zavřené
// Vlna = 1 + nejdelší řetěz otevřených blokací; tickety bez otevřené blokace jsou ve vlně 1.
// Neznámé ID v blokaci (ani otevřené, ani v řádku `closed`) a duplicitní řádek jsou chyba.
// Bez závislostí; Node 24 spouští TypeScript bez build kroku (type stripping), typy hlídá
// `pnpm typecheck` přes scripts/tsconfig.json.
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const lines = readFileSync(join(here, 'system-nad-agentem-blokovano.tsv'), 'utf8')
  .split('\n')
  .filter((l) => l.trim() !== '' && !l.startsWith('#'));

type Row = { id: string; blockers: string[]; name: string };

const closed = new Set<string>();   // už zavřené issues nebo PR (jen data)
const toClose = new Set<string>();  // návrh je zavřít; v grafu se berou jako zavřené, na GitHubu jsou zatím otevřené
const rows: Row[] = [];
for (const l of lines) {
  const [id = '', blockers = '', name = ''] = l.split('\t').map((s) => s.trim());
  const list = blockers.split(',').map((b) => b.trim()).filter(Boolean);
  if (id === 'closed') { list.forEach((b) => closed.add(b)); continue; }
  if (id === 'to_close') { list.forEach((b) => { closed.add(b); toClose.add(b); }); continue; }
  rows.push({ id, blockers: list, name });
}

const known = new Map<string, Row>();
for (const r of rows) {
  if (known.has(r.id)) throw new Error(`Duplicitní řádek ${r.id}`);
  if (closed.has(r.id)) throw new Error(`Ticket ${r.id} je zároveň otevřený i v řádku closed`);
  known.set(r.id, r);
}
for (const r of rows) {
  for (const b of r.blockers) {
    if (!known.has(b) && !closed.has(b)) throw new Error(`Neznámé ID ${b} v blokaci ${r.id}`);
  }
}

const args = process.argv.slice(2);
if (args.includes('--check')) {
  const gh = (state: string): string[] => (JSON.parse(execFileSync('gh', ['issue', 'list', '--repo', 'tomaslachmann/remeslobot-app', '--state', state, '--limit', '500', '--json', 'number'], { encoding: 'utf8' })) as { number: number }[]).map((i) => String(i.number));
  const open = new Set(gh('open'));
  const problems: string[] = [];
  for (const id of known.keys()) if (/^\d+$/.test(id) && !open.has(id)) problems.push(`#${id} není otevřené`);
  for (const id of closed) if (/^\d+$/.test(id) && open.has(id) && !toClose.has(id)) problems.push(`#${id} v řádku closed je otevřené (patří do to_close?)`);
  for (const id of toClose) if (!open.has(id)) problems.push(`#${id} v řádku to_close už není otevřené (přesuň do closed)`);
  for (const id of open) if (!known.has(id) && !toClose.has(id)) problems.push(`#${id} je otevřené, ale v tabulce chybí`);
  if (problems.length) { console.error(problems.join('\n')); process.exit(1); }
  console.log(`--check: tabulka odpovídá GitHubu (${open.size} otevřených).`);
}

const open = (id: string): boolean => known.has(id);
const wave = new Map<string, number>();
const visiting = new Set<string>();
// Volá se jen pro ID z tabulky (`known`), proto `!`.
function depth(id: string): number {
  const cached = wave.get(id);
  if (cached !== undefined) return cached;
  if (visiting.has(id)) throw new Error(`Cyklus přes ${id}`);
  visiting.add(id);
  const openBlockers = known.get(id)!.blockers.filter(open);
  const d = openBlockers.length === 0 ? 1 : 1 + Math.max(...openBlockers.map(depth));
  visiting.delete(id);
  wave.set(id, d);
  return d;
}
for (const r of rows) depth(r.id);

const byWave = new Map<number, string[]>();
for (const r of rows) {
  const w = wave.get(r.id)!;
  const ids = byWave.get(w) ?? [];
  ids.push(r.id);
  byWave.set(w, ids);
}
const sortIds = (a: string, b: string): number => {
  const na = /^\d+$/.test(a), nb = /^\d+$/.test(b);
  if (na && nb) return Number(a) - Number(b);
  if (na) return -1;
  if (nb) return 1;
  return a.localeCompare(b, 'cs', { numeric: true });
};
const label = (id: string): string => (/^\d+$/.test(id) ? `#${id}` : id);

console.log(`Tickety: ${rows.length} otevřených (${closed.size} zavřených jako data), vln: ${byWave.size}\n`);
for (const w of [...byWave.keys()].sort((a, b) => a - b)) {
  console.log(`Vlna ${w}: ${byWave.get(w)!.sort(sortIds).map(label).join(', ')}`);
}

function longestPaths(id: string): string[][] {
  const openBlockers = known.get(id)!.blockers.filter(open);
  if (openBlockers.length === 0) return [[id]];
  const best = Math.max(...openBlockers.map(depth));
  return openBlockers.filter((b) => depth(b) === best).flatMap((b) => longestPaths(b).map((p) => [...p, id]));
}
const targets = args.filter((a) => !a.startsWith('--'));
for (const t of targets.length ? targets : ['45', '61', '30', '82', 'N11']) {
  if (!open(t)) { console.log(`\nCíl ${label(t)} není v tabulce.`); continue; }
  console.log(`\nKritické cesty k ${label(t)} (délka ${wave.get(t)}):`);
  for (const p of longestPaths(t)) console.log('  ' + p.map(label).join(' → '));
}
