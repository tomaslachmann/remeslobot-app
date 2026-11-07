import { readFileSync } from 'node:fs';
import type { ExportItem } from '../exportDocument.ts';
import type { Judged } from '../verdicts.ts';

/**
 * Jeden druh položky exportu: všechno, co se u soudce liší podle druhu. Nový druh je nová složka
 * s modulem a řádek v `registry.ts`; jádro (`SolJudge`, `suite`, `summary`) se podle druhu nevětví.
 */
export type JudgeKind = {
  readonly name: string;
  /** Striktní schéma dnešního soudce. */
  readonly schema: { name: string; schema: object };
  /** Zprávy v pořadí dnešního soudce, jako šablona pro `llm-rubric`. */
  readonly rubricPrompt: string;
  /** Text dnešního `judge.md`, jediný zdroj instrukcí. */
  instructions(): string;
  /** Co soudce dostane navíc k instrukcím. */
  vars(item: ExportItem): Record<string, string>;
  /** Odpověď Solu na verdikt. `null` = nejde přečíst. */
  read(claims: string[], answer: unknown): Judged | null;
  /** Prošel dnešní soudce? `null` = verdikt nemá. */
  currentPass(verdict: unknown): boolean | null;
};

const API = new URL('../../../../', import.meta.url);

export function readInstructions(path: string): string {
  return readFileSync(new URL(path, API), 'utf8').trim();
}

export function strictObject(properties: Record<string, unknown>): object {
  return { type: 'object', properties, required: Object.keys(properties), additionalProperties: false };
}
