import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

// Vrátí, co výjimce chybí (např. „nemá důvod“), nebo null, když je v pořádku.
export type ReasonRule = (reason: string) => string | null;

export const requireReason: ReasonRule = (reason) => (reason.trim() ? null : 'nemá důvod');

type Options = {
  // Cesta k JSON objektu {cesta: důvod} relativně ke kořeni repa.
  file: string;
  // Kdy výjimka přestává platit, do hlášky o nepoužité výjimce.
  unusedHint: string;
  rule?: ReasonRule;
};

// Seznam výjimek z pravidla kontroly souborů repa. Výjimka bez platného důvodu je chyba
// a nepoužitá výjimka taky, aby seznam nezastarával.
export class ExceptionList {
  readonly errors: string[] = [];
  private readonly unused = new Set<string>();
  private readonly invalid = new Set<string>();
  private readonly unusedHint: string;

  private constructor(entries: Record<string, unknown>, unusedHint: string, rule: ReasonRule) {
    this.unusedHint = unusedHint;
    for (const [path, reason] of Object.entries(entries)) {
      const problem = typeof reason === 'string' ? rule(reason) : 'nemá důvod';
      if (problem) {
        this.errors.push(`Výjimka ${path} ${problem}.`);
        this.invalid.add(path);
      } else {
        this.unused.add(path);
      }
    }
  }

  // Nečitelný seznam ukončí kontrolu s kódem 1.
  static load(repo: string, { file, unusedHint, rule = requireReason }: Options): ExceptionList {
    try {
      const entries: unknown = JSON.parse(readFileSync(resolve(repo, file), 'utf8'));
      if (!entries || Array.isArray(entries) || typeof entries !== 'object') throw new Error('očekáván objekt cest a důvodů');
      return new ExceptionList(entries as Record<string, unknown>, unusedHint, rule);
    } catch (error) {
      console.error(`Nelze načíst výjimky: ${error instanceof Error ? error.message : String(error)}`);
      process.exit(1);
    }
  }

  // Soubor porušuje pravidlo: má výjimku? Neplatná výjimka se už nahlásila, soubor se znovu nehlásí.
  covers(path: string): boolean {
    return this.unused.delete(path) || this.invalid.has(path);
  }

  unusedErrors(): string[] {
    return [...this.unused].map((path) => `Výjimka ${path} už neplatí (${this.unusedHint}); smaž ji.`);
  }
}
