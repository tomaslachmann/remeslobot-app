#!/usr/bin/env node
// Vlny a kritické cesty z jediné tabulky závislostí (system-nad-agentem-blokovano.tsv).
// Použití: node docs/fable/system-nad-agentem-vlny.mjs [cíl …]   (cíl = číslo issue nebo N-ticket; výchozí 45 61 30 52)
// Vlna = 1 + nejdelší řetěz otevřených blokací; tickety bez otevřené blokace jsou ve vlně 1.
// Bez závislostí (Node 24+).
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const rows = readFileSync(join(here, 'system-nad-agentem-blokovano.tsv'), 'utf8')
  .split('\n')
  .filter((l) => l.trim() !== '' && !l.startsWith('#'))
  .map((l) => {
    const [id, blockers = '', name = ''] = l.split('\t');
    return { id: id.trim(), blockers: blockers.split(',').map((b) => b.trim()).filter(Boolean), name: name.trim() };
  });

const known = new Map(rows.map((r) => [r.id, r]));
const open = (id) => known.has(id);

// kontrola cyklů a výpočet vln (nejdelší cesta)
const wave = new Map();
const visiting = new Set();
function depth(id) {
  if (wave.has(id)) return wave.get(id);
  if (visiting.has(id)) throw new Error(`Cyklus přes ${id}`);
  visiting.add(id);
  const row = known.get(id);
  const openBlockers = row.blockers.filter(open);
  const d = openBlockers.length === 0 ? 1 : 1 + Math.max(...openBlockers.map(depth));
  visiting.delete(id);
  wave.set(id, d);
  return d;
}
for (const r of rows) depth(r.id);

const byWave = new Map();
for (const r of rows) {
  const w = wave.get(r.id);
  if (!byWave.has(w)) byWave.set(w, []);
  byWave.get(w).push(r.id);
}
const sortIds = (a, b) => {
  const na = /^\d+$/.test(a), nb = /^\d+$/.test(b);
  if (na && nb) return Number(a) - Number(b);
  if (na) return -1;
  if (nb) return 1;
  return Number(a.slice(1)) - Number(b.slice(1));
};
const label = (id) => (/^\d+$/.test(id) ? `#${id}` : id);

console.log(`Tickety: ${rows.length}, vln: ${byWave.size}\n`);
for (const w of [...byWave.keys()].sort((a, b) => a - b)) {
  console.log(`Vlna ${w}: ${byWave.get(w).sort(sortIds).map(label).join(', ')}`);
}

// všechny nejdelší cesty k cíli
function longestPaths(id) {
  const row = known.get(id);
  const openBlockers = row.blockers.filter(open);
  if (openBlockers.length === 0) return [[id]];
  const best = Math.max(...openBlockers.map(depth));
  return openBlockers.filter((b) => depth(b) === best).flatMap((b) => longestPaths(b).map((p) => [...p, id]));
}
const targets = process.argv.slice(2).length ? process.argv.slice(2) : ['45', '61', '30', '52'];
for (const t of targets) {
  if (!open(t)) { console.log(`\nCíl ${label(t)} není v tabulce.`); continue; }
  console.log(`\nKritické cesty k ${label(t)} (délka ${wave.get(t)}):`);
  for (const p of longestPaths(t)) console.log('  ' + p.map(label).join(' → '));
}
