import { readFileSync } from 'node:fs';
import type { ExportItem } from '../exportDocument.ts';
import { isRecord } from '../record.ts';
import type { Judged } from '../verdicts.ts';

/**
 * Jeden druh položky exportu: všechno, co se u soudce liší podle druhu. Nový druh je nová složka
 * s modulem a řádek v `registry.ts`; jádro (`Judge`, `suite`, `summary`) se podle druhu nevětví.
 */
export type JudgeKind = {
  readonly name: string;
  /** Striktní schéma soudce. */
  readonly schema: { name: string; schema: object };
  /** Zprávy pro soudce ve správném pořadí, jako šablona pro `llm-rubric`. */
  readonly rubricPrompt: string;
  /** Text `judge.md`, jediný zdroj instrukcí. */
  instructions(): string;
  /** Co soudce dostane navíc k instrukcím. */
  vars(item: ExportItem): Record<string, string>;
  /** Odpověď soudce na verdikt, `vars` je, co dostal. `null` = nejde přečíst nebo si ji soudce nedoložil. */
  read(claims: string[], answer: unknown, vars: Record<string, unknown>): Judged | null;
};

const API = new URL('../../../../', import.meta.url);

/**
 * Důkazy položky pro soudce (#601), `{}` = nejsou nebo je tvrzení nepotřebuje (`evidence_needed`) a prompt je stejný jako bez nich. Export v důkazech
 * znovu nese data, která soudce dostane jinde (`copyKey`); jen přesně shodná kopie se vynechá.
 */
export function evidenceField(item: ExportItem, copyKey: string, original: unknown): { evidence?: Record<string, unknown> } {
  if (item.evidence_needed === false || !isRecord(item.evidence)) {
    return {};
  }
  const { [copyKey]: copy, ...rest } = item.evidence;

  return { evidence: JSON.stringify(copy) === JSON.stringify(original) ? rest : item.evidence };
}

export function readInstructions(path: string): string {
  return readFileSync(new URL(path, API), 'utf8').trim();
}

export function strictObject(properties: Record<string, unknown>): object {
  return { type: 'object', properties, required: Object.keys(properties), additionalProperties: false };
}
