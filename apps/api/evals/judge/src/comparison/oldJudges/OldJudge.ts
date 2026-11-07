import { record } from '../../record.ts';
import type { JudgeKind } from '../../kinds/JudgeKind.ts';
import type { ClaimVerdict } from '../../verdicts.ts';

/**
 * Starý soudce ve srovnání (#568): `JudgeCheck` a `SentenceJudge` jsou dva moduly za tímhle rozhraním
 * a výsledky se hlásí zvlášť. Srovnání se podle soudce nevětví. Druh a schéma bere ze `src/kinds/`,
 * model z uložených volání, nic z toho tu není napsané natvrdo.
 */

/** Verdikty k tvrzením v pořadí položky a známka přirozenosti, pokud ji soudce dává. */
export type OldRead = { verdicts: ClaimVerdict[]; naturalness: number | null };

/** Co soudce v uloženém volání skutečně četl. */
export type JudgedRequest = { instructions: string; claims: string[]; text: string[]; context: unknown };

export type OldJudge = {
  readonly name: string;
  readonly kind: JudgeKind;
  /** `current_verdict` z exportu. `null` = soudce verdikt nemá nebo je nečitelný. */
  read(verdict: unknown, claims: string[]): OldRead | null;
  /** Text, který soudce posuzuje; podle něj se položka páruje se značkou člověka. */
  answer(item: { text: string[]; context: unknown }): string[];
  /** Požadavek z `*.model-calls.json`. `null` = starší tvar, který se srovnávat nedá. */
  request(request: Record<string, unknown>): JudgedRequest | null;
};

/** Text první zprávy uloženého požadavku. */
export function firstMessageText(request: Record<string, unknown>): string | null {
  const messages = Array.isArray(request.messages) ? request.messages : [];
  const content: unknown = record(messages[0]).content;
  const text = record(Array.isArray(content) ? content[0] : null).text;

  return typeof text === 'string' ? text : null;
}

export function parsedJson(text: string): unknown {
  try {
    return JSON.parse(text);
  } catch {
    return null;
  }
}
