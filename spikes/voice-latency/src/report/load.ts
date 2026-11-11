// Načtení deníků JSONL (všechny v data/, nebo soubory z argumentů).
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

export type Row = { type: string; at: number; call?: string | null; [key: string]: any };

export function loadRows(files: readonly string[], dataDir: string): Row[] {
  const paths = files.length > 0 ? files : readdirSync(dataDir).filter((f) => f.endsWith('.jsonl')).map((f) => join(dataDir, f));
  return paths.flatMap((path) =>
    readFileSync(path, 'utf8')
      .split('\n')
      .filter((line) => line.trim() !== '')
      .map((line) => JSON.parse(line) as Row),
  );
}
