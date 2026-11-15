import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { TestContext } from 'node:test';
import type { ProviderResponse } from 'promptfoo';
import Judge from '../src/Judge.ts';
import { KEY_GUARDS } from './fixtures.ts';

/** Společné pro testy označené sady: falešný Sol, vymyšlené položky a dočasná složka. */

export const REAL_SET = new URL('../labels/labelled-v1.json', import.meta.url).pathname;

export type Answer = 'holds' | 'fails' | 'unsure' | 'error';

export const REASON = 'Důvod Solu.';

export function conversationAnswer(answer: Answer): ProviderResponse {
  return answer === 'error' ? { error: 'project_spend_limit_exceeded', cost: 0 } : { output: JSON.stringify({ verdict: answer, reason: REASON }), cost: 0.002 };
}

export function sentenceAnswer(answer: Answer, claims: number): ProviderResponse {
  if (answer === 'error') {
    return { error: 'project_spend_limit_exceeded', cost: 0 };
  }
  const all = Array.from({ length: claims }, (_, claim) => claim);

  return {
    output: JSON.stringify(answer === 'holds' ? { holds: all, others: [], naturalness: 4 } : { holds: all.slice(1), others: [{ claim: 0, verdict: answer, reason: REASON }], naturalness: 2 }),
    cost: 0.003,
  };
}

/** Sol, který odpověď pozná z tvrzení: `@holds`, `@fails`, `@unsure`, `@error`. Věta může mít víc tvrzení. */
export function scriptedSol() {
  const calls: string[] = [];
  const judge = new Judge(undefined, async (kind) => ({
    callApi: async (prompt: string) => {
      calls.push(kind.name);
      const answer = (['error', 'fails', 'unsure', 'holds'] as const).find((candidate) => prompt.includes(`@${candidate}`));
      assert.ok(answer, 'tvrzení nemá značku odpovědi');
      const claims = (prompt.match(/\\"claim\\":/g) ?? []).length;

      return kind.name === 'conversation' ? conversationAnswer(answer) : sentenceAnswer(answer, claims);
    },
  }));

  return { judge, calls };
}

let counter = 0;

export function item(kind: 'conversation' | 'change_sentence', human_label: unknown, answer: Answer | Answer[], human_note: string | null = null) {
  counter += 1;
  const id = `item-${counter}`;
  const claims = (Array.isArray(answer) ? answer : [answer]).map((value) => `Tvrzení ${id} @${value}`);
  const reply = `Odpověď ${id}`;
  const context = kind === 'conversation' ? { conversation: [{ from: 'tradesman', channel: 'app', body: 'Dotaz' }, { from: 'assistant', channel: 'app', body: reply }] } : { today: '2026-11-07', changes: [] };

  return { id, case: `case-${kind}`, kind, batch: 1, claims, claim_proposed_by_agent: false, text: [reply], context, human_label, human_note };
}

export const conversationItem = (label: unknown, answer: Answer, note: string | null = null) => item('conversation', label, answer, note);

export const sentenceItem = (label: unknown, answer: Answer | Answer[], note: string | null = null) => item('change_sentence', label, answer, note);

export function workspace(t: TestContext) {
  const directory = mkdtempSync(join(tmpdir(), 'sol-labelled-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const summary = join(directory, 'summary.md');
  const verdicts = join(directory, 'judge-verdicts.json');
  const set = join(directory, 'labelled.json');
  const write = (items: unknown[], format_version: unknown = 1) => writeFileSync(set, JSON.stringify({ format_version, description: 'test', items }));

  return {
    directory,
    verdicts,
    set,
    write,
    env: { ...KEY_GUARDS, GITHUB_STEP_SUMMARY: summary, ANTHROPIC_API_KEY: 'test-not-a-key' },
    readSummary: () => readFileSync(summary, 'utf8'),
    output: () => JSON.parse(readFileSync(verdicts, 'utf8')),
  };
}

/** Falešný Sol, kterému všechno platí, u věty všechna tvrzení položky. Zapíše, co ke kterému druhu a položce přišlo. */
export function everythingHoldsSol() {
  const calls: { kind: string; id: unknown; prompt: string }[] = [];
  const judge = new Judge(undefined, async (kind) => ({
    callApi: async (prompt: string, context?: { vars?: Record<string, unknown> }) => {
      calls.push({ kind: kind.name, id: context?.vars?.item_id, prompt });

      return kind.name === 'conversation' ? conversationAnswer('holds') : sentenceAnswer('holds', (context?.vars?.claims as unknown[]).length);
    },
  }));

  return { judge, calls };
}
