// Načtení skriptů spiku #109 z docs/research/dictation-stt-scripts.md (strukturované bloky, ne parser češtiny):
// text k přečtení, keyterms, „schválně mimo keyterms“ a entity s ručně psanými přijatelnými zápisy.
// Formát entity: řádek `- varianta | varianta`; u oprav `- a | b; slovo; c | d` (každá část dělená `;` je samostatná entita).
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

export type Entity = {
  /** Přijatelné zápisy, první je zápis ze skriptu. */
  variants: string[];
  /** Entita je součástí opravy (originál, opravné slovo, opravená hodnota). */
  correction: boolean;
};

export type Script = {
  number: string;
  title: string;
  /** Text k přečtení bez značek pauz. */
  text: string;
  keyterms: string[];
  outOfList: string[];
  entities: Entity[];
};

const SCRIPTS_RELATIVE = 'docs/research/dictation-stt-scripts.md';
const repoRoot = join(dirname(fileURLToPath(import.meta.url)), '../../../..');

/** Skripty v tomto checkoutu; ve worktree spiku (`.worktrees/<název>`) jinak v hlavním checkoutu, kde zatím mohou být necommitnuté. */
export const DEFAULT_SCRIPTS = [join(repoRoot, SCRIPTS_RELATIVE), join(repoRoot.replace(/\/\.worktrees\/[^/]+$/, ''), SCRIPTS_RELATIVE)].find((path) => existsSync(path)) ?? join(repoRoot, SCRIPTS_RELATIVE);

const splitList = (line: string): string[] =>
  line
    .split(/,\s+/)
    .map((item) => item.trim())
    .filter((item) => item !== '');

export function spokenText(lines: readonly string[]): string {
  return lines
    .map((line) => line.replace(/^>\s?/, ''))
    .join(' ')
    .replace(/\((?:dlouhá )?pauza\)/g, ' ')
    .replace(/…/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

export function parseScripts(markdown: string): Map<string, Script> {
  const scripts = new Map<string, Script>();
  for (const section of markdown.split(/^## (?=\d\d: )/m).slice(1)) {
    const [header = '', ...body] = section.split('\n');
    const match = /^(\d\d): (.*)$/.exec(header);
    if (match === null) continue;
    const textLines: string[] = [];
    const script: Script = { number: match[1]!, title: match[2]!.trim(), text: '', keyterms: [], outOfList: [], entities: [] };
    let mode: 'none' | 'text' | 'entities' = 'none';
    for (const line of body) {
      if (line.startsWith('---')) break;
      if (line.startsWith('**Text**')) mode = 'text';
      else if (line.startsWith('**Keyterms:**')) script.keyterms = splitList(line.slice('**Keyterms:**'.length));
      else if (line.startsWith('**Schválně mimo keyterms:**')) script.outOfList = splitList(line.slice('**Schválně mimo keyterms:**'.length));
      else if (line.startsWith('**Entity')) mode = 'entities';
      else if (mode === 'text' && line.startsWith('>')) textLines.push(line);
      else if (mode === 'entities' && line.startsWith('- ')) {
        const parts = line.slice(2).split(';');
        for (const part of parts) {
          const variants = part.split('|').map((variant) => variant.trim()).filter((variant) => variant !== '');
          if (variants.length > 0) script.entities.push({ variants, correction: parts.length > 1 });
        }
      }
    }
    script.text = spokenText(textLines);
    scripts.set(script.number, script);
  }
  return scripts;
}

export function loadScripts(path = DEFAULT_SCRIPTS): Map<string, Script> {
  return parseScripts(readFileSync(path, 'utf8'));
}

/**
 * Keyterms nahrávky: malý JSON vedle souboru `<název>.keyterms.json` ve tvaru `{ "keyterms": ["Horáková", "sifon"] }`
 * (přebije skript), jinak keyterms ze skriptu podle čísla nahrávky.
 */
export function keytermsFor(recordingPath: string, number: string, scripts: ReadonlyMap<string, Script>, explicitFile?: string): string[] {
  const sidecar = explicitFile ?? recordingPath.replace(/\.[^./]+$/, '.keyterms.json');
  if (existsSync(sidecar)) {
    const parsed = JSON.parse(readFileSync(sidecar, 'utf8')) as { keyterms?: unknown };
    if (!Array.isArray(parsed.keyterms) || !parsed.keyterms.every((item) => typeof item === 'string')) throw new Error(`${sidecar}: chybí pole keyterms (pole řetězců)`);
    return parsed.keyterms as string[];
  }
  const script = scripts.get(number);
  if (script === undefined) throw new Error(`Skript ${number} není v souboru skriptů`);
  return script.keyterms;
}
