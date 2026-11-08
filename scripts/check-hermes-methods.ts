import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import ts from 'typescript';
import { repoFiles } from './shared/repo-files.ts';
import { repoRoot, report } from './shared/repo.ts';
import { isTypeScriptTest, readRepoFile } from './shared/source-files.ts';

// Hermes v aplikaci nemá některé metody, které Node má (#679): testy běží na Node, takže
// je neodhalí a aplikace spadne až v telefonu (PR #613 tak shodil Rozhovor). Kontrola projde
// kód, který běží v aplikaci (mobil a balíček contracts, který mobil importuje ze zdrojů),
// a selže na přístupu k metodě ze seznamu hermes-missing-methods.json;
// u každé metody je tam náhrada a jak se nepřítomnost ověřila. Nová metoda = nový záznam.
// Hledá se v syntaxi (TypeScript compiler API), ne v textu: komentář ani řetězec kontrolu neshodí.
// Použití: node scripts/check-hermes-methods.ts [kořen repa]
const repo = repoRoot(process.argv[2]);
const LIST = 'scripts/hermes-missing-methods.json';

type Method = { instead: string; verified: string };

// Kód, který běží v aplikaci: mobil a workspace balíčky, které mobil importuje ze zdrojů
// (@remeslobot/contracts exportuje přímo src/index.ts, Metro ho balí do aplikace).
const app = String.raw`^(apps/mobile|packages/contracts)/src/`;
// Testy a příběhy (Storybook) se nekontrolují, stejně jako pomocníci, které používají jen ony.
const excluded = [/\.stories\.tsx?$/i, new RegExp(String.raw`${app}(.*/)?(testSupport|stories)/`)];
const source = new RegExp(String.raw`${app}.*\.(tsx?|mts|cts)$`, 'i');

function loadMethods(): { methods: Map<string, Method>; problems: string[] } {
  let entries: unknown;
  try {
    entries = JSON.parse(readFileSync(resolve(repo, LIST), 'utf8'));
    if (!entries || Array.isArray(entries) || typeof entries !== 'object') throw new Error('očekáván objekt metod');
  } catch (error) {
    console.error(`Nelze načíst seznam metod ${LIST}: ${error instanceof Error ? error.message : String(error)}`);
    process.exit(1);
  }
  const methods = new Map<string, Method>();
  const problems: string[] = [];
  for (const [name, entry] of Object.entries(entries as Record<string, unknown>)) {
    const { instead, verified } = (entry ?? {}) as Record<string, unknown>;
    const missing = [
      typeof instead === 'string' && instead.trim() ? null : 'náhradu (instead)',
      typeof verified === 'string' && verified.trim() ? null : 'ověření (verified)',
    ].filter((part) => part !== null);
    if (missing.length) problems.push(`Metoda ${name} v ${LIST} nemá ${missing.join(' ani ')}.`);
    else methods.set(name, { instead: instead as string, verified: verified as string });
  }
  return { methods, problems };
}

// Jméno vlastnosti, ke které výraz přistupuje: x.m, x?.m, x['m'], x?.['m'] i rozbalení
// const { m } = x, const { m: y } = x, const { 'm': y } = x a const { ['m']: y } = x.
function accessedName(node: ts.Node): ts.Identifier | ts.PrivateIdentifier | ts.StringLiteralLike | null {
  if (ts.isPropertyAccessExpression(node)) return node.name;
  if (ts.isElementAccessExpression(node) && ts.isStringLiteralLike(node.argumentExpression)) return node.argumentExpression;
  if (ts.isBindingElement(node) && ts.isObjectBindingPattern(node.parent)) {
    const key = node.propertyName ?? node.name;
    if (ts.isIdentifier(key) || ts.isStringLiteralLike(key)) return key;
    if (ts.isComputedPropertyName(key) && ts.isStringLiteralLike(key.expression)) return key.expression;
  }
  return null;
}

// Přístup k metodě stačí: i odkaz bez volání (x.toSorted.call(…), předání dál) v Hermesu selže.
function findAccesses(path: string, content: string, methods: Map<string, Method>): string[] {
  const kind = /\.tsx$/i.test(path) ? ts.ScriptKind.TSX : ts.ScriptKind.TS;
  // Rodiče uzlů potřebuje rozpoznání rozbalení objektu (node.parent u BindingElement).
  const file = ts.createSourceFile(path, content, ts.ScriptTarget.Latest, true, kind);
  const found: string[] = [];
  const visit = (node: ts.Node): void => {
    const name = accessedName(node);
    const method = name && methods.get(name.text);
    if (name && method) {
      const line = file.getLineAndCharacterOfPosition(name.getStart(file)).line + 1;
      found.push(`${path}:${line}: ${name.text} Hermes v aplikaci nemá; použij ${method.instead}.`);
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return found;
}

const { methods, problems } = loadMethods();
for (const path of repoFiles(repo, { untracked: true, excluded })) {
  if (!source.test(path) || isTypeScriptTest(path)) continue;
  const content = readRepoFile(repo, path);
  if (content !== null) problems.push(...findAccesses(path, content, methods));
}
report(problems, 'Kód, který běží v aplikaci (apps/mobile/src, packages/contracts/src), nepoužívá metody, které Hermes nemá.');
