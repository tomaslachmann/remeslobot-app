// Deník měření: jeden JSON objekt na řádek, časy jsou wall clock v ms (Date.now()).
import { appendFileSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { settings } from '../config/settings.ts';

export type Entry = { type: string; [key: string]: unknown };

export type Journal = { write(entry: Entry): void; readonly file: string };

export function openJournal(name = settings.journalName): Journal {
  mkdirSync(settings.dataDir, { recursive: true });
  const file = join(settings.dataDir, name);
  return {
    file,
    write(entry) {
      appendFileSync(file, `${JSON.stringify({ at: Date.now(), ...entry })}\n`);
    },
  };
}

/** Telefonní číslo do deníku jen zkrácené. */
export function maskNumber(value: unknown): string | undefined {
  return typeof value === 'string' && value.length > 3 ? `…${value.slice(-3)}` : undefined;
}
