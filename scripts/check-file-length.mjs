import { execFileSync } from 'node:child_process';
import { lstatSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const repo = resolve(process.argv[2] ?? fileURLToPath(new URL('..', import.meta.url)));
// Migrace a konfigurace frameworku mají vlastní strukturu; schema.ts generuje OpenAPI.
const excluded = [/(^|\/)migrations\//, /^apps\/api\/config\//, /^packages\/contracts\/src\/schema\.ts$/];
let errors = 0;
let exceptions;
try {
  exceptions = JSON.parse(readFileSync(resolve(repo, 'scripts/file-length-exceptions.json'), 'utf8'));
  if (!exceptions || Array.isArray(exceptions) || typeof exceptions !== 'object') throw new Error('očekáván objekt cest a důvodů');
} catch (error) {
  console.error(`Nelze načíst výjimky: ${error.message}`);
  process.exit(1);
}

const unused = new Set();
const invalid = new Set();
for (const [path, reason] of Object.entries(exceptions)) {
  if (typeof reason !== 'string' || !reason.trim()) {
    console.error(`Výjimka ${path} nemá důvod.`);
    errors++;
    invalid.add(path);
  } else {
    unused.add(path);
  }
}

function isTest(path) {
  if (path.endsWith('.php')) return path.startsWith('apps/api/tests/');
  return /(^|\/)__tests__\//.test(path) || /\.(test|spec)\.[cm]?tsx?$/.test(path);
}

const files = execFileSync('git', ['ls-files', '-z', '--cached', '--others', '--exclude-standard', '--', 'apps', 'packages'], { cwd: repo, encoding: 'utf8' }).split('\0');
for (const path of new Set(files)) {
  if (!path || !/\.(php|tsx?|mts|cts)$/.test(path) || excluded.some((pattern) => pattern.test(path))) continue;
  let stat;
  try {
    stat = lstatSync(resolve(repo, path));
  } catch (error) {
    if (error.code === 'ENOENT') continue;
    throw error;
  }
  if (!stat.isFile()) continue;
  const content = readFileSync(resolve(repo, path), 'utf8');
  const lines = content === '' ? 0 : content.split('\n').length - (content.endsWith('\n') ? 1 : 0);
  const limit = isTest(path) ? 500 : 300;
  if (lines > limit) {
    if (unused.delete(path) || invalid.has(path)) continue;
    console.error(`${path}: ${lines} řádků (limit ${limit})`);
    errors++;
  }
}
for (const path of unused) {
  console.error(`Výjimka ${path} už neplatí (soubor chybí, je vyjmutý nebo pod limitem); smaž ji.`);
  errors++;
}
if (errors) process.exitCode = 1;
else console.log('Délka souborů vyhovuje.');
