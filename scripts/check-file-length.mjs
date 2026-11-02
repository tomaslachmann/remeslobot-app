import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const repo = resolve(process.argv[2] ?? fileURLToPath(new URL('..', import.meta.url)));
const exceptions = JSON.parse(readFileSync(resolve(repo, 'scripts/file-length-exceptions.json'), 'utf8'));
let errors = 0;

if (!exceptions || Array.isArray(exceptions) || typeof exceptions !== 'object') {
  throw new Error('Výjimky musí být objekt: cesta → důvod.');
}
for (const [path, reason] of Object.entries(exceptions)) {
  if (typeof reason !== 'string' || !reason.trim()) {
    console.error(`Výjimka ${path} nemá důvod.`);
    errors++;
  }
}

function walk(directory) {
  for (const entry of readdirSync(resolve(repo, directory), { withFileTypes: true })) {
    const path = `${directory}/${entry.name}`;
    if (entry.isDirectory()) {
      if (!['vendor', 'node_modules', 'migrations'].includes(entry.name) && path !== 'apps/api/config') walk(path);
      continue;
    }
    if (!entry.isFile() || !/\.(php|tsx?|mts|cts)$/.test(entry.name) || path === 'packages/contracts/src/schema.ts') continue;
    const text = readFileSync(resolve(repo, path), 'utf8');
    const lines = text === '' ? 0 : text.split('\n').length - (text.endsWith('\n') ? 1 : 0);
    const test = /(^|\/)(tests?|__tests__)(\/|$)/i.test(path) || /\.(test|spec)\.[cm]?tsx?$/.test(entry.name) || /Test\.php$/.test(entry.name);
    const limit = test ? 500 : 300;
    if (lines > limit && !(typeof exceptions[path] === 'string' && exceptions[path].trim())) {
      console.error(`${path}: ${lines} řádků (limit ${limit})`);
      errors++;
    }
  }
}

for (const directory of ['apps', 'packages']) walk(directory);
if (errors) process.exitCode = 1;
else console.log('Délka souborů vyhovuje.');
