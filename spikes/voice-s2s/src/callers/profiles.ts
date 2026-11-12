// Profil volajícího podle čísla z data/callers.json (gitignore: osobní údaje a čísla do gitu nepatří).
// Klíč je číslo jen z číslic v mezinárodním tvaru bez „+“ (strukturovaný identifikátor E.164, ADR 0041).
// Neznámé nebo skryté číslo = bez profilu.
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { settings } from '../config/settings.ts';

export type CallerProfile = {
  name: string;
  openJob?: string;
  lastContact?: string;
  /** Dřívější zakázky a kontakty (dlouhý profil). */
  history?: string[];
};

const digits = (value: unknown): string => (typeof value === 'string' ? value.replace(/\D/g, '') : '');

/** Číslo volajícího pro zápis poptávky: jen číslice (E.164 bez „+“), null = skryté nebo neznámé. */
export const callerNumberOf = (from: unknown): string | null => digits(from) || null;

export function profileFor(from: unknown): CallerProfile | null {
  const number = digits(from);
  const file = join(settings.dataDir, 'callers.json');
  if (number === '' || !existsSync(file)) return null;
  const profiles = JSON.parse(readFileSync(file, 'utf8')) as Record<string, CallerProfile>;
  return profiles[number] ?? null;
}
