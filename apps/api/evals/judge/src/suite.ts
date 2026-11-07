import { readFileSync } from 'node:fs';
import type { ApiProvider, EvaluateTestSuite, TestCase } from 'promptfoo';

/**
 * Sada promptfoo nad exportem `*.judgments.json` (#565, `format_version` 1). Posuzovaný text
 * vrací poskytovatel `echo`, každou položku posoudí `llm-rubric` soudcem z `defaultTest.options.provider`;
 * vlastní soudce tvrzení nemá, takže výchozí soudce promptfoo se nikdy nepoužije.
 *
 * Sol dostane totéž co dnešní soudci a ve stejném pořadí zpráv: instrukce z jejich `judge.md`
 * (čtené přímo, beze změny obsahu), u rozhovoru JSON `{claim, conversation}` jako `StructuredAsk::ask()`,
 * u věty prefix `{claims, sentence_data}` a zprávu „Věta: …“ jako `SentenceJudge::verdicts()`.
 * Důkazy (`evidence`) se neposílají: dnešní soudci je nevidí a rozhovor by šel dvakrát až třikrát.
 */

export type Kind = 'conversation' | 'change_sentence';

export type ExportItem = {
  id: string;
  case: string;
  run: number;
  kind: string;
  variant: string | null;
  status: string;
  claims: string[];
  text: string[];
  current_verdict: unknown;
  context: unknown;
};

export type ExportDocument = { format_version: number; items: ExportItem[] };

const API = new URL('../../../', import.meta.url);

/** Instrukce dnešních soudců, jediný zdroj textu. */
export const INSTRUCTIONS: Record<Kind, string> = {
  conversation: 'app/Domain/Evals/Kinds/Turn/Outcome/Judge/judge.md',
  change_sentence: 'app/Domain/Evals/Kinds/Turn/Outcome/ChangeSentence/judge.md',
};

/** `rubricPrompt` podle druhu: zprávy v pořadí dnešního soudce. */
export const RUBRIC_PROMPTS: Record<Kind, string> = {
  conversation: JSON.stringify([
    { role: 'system', content: '{{ instructions }}' },
    { role: 'user', content: '{{ judge_input }}' },
  ]),
  change_sentence: JSON.stringify([
    { role: 'system', content: '{{ instructions }}' },
    { role: 'system', content: '{{ judge_context }}' },
    { role: 'user', content: '{{ judge_input }}' },
  ]),
};

export function instructions(kind: Kind): string {
  return readFileSync(new URL(INSTRUCTIONS[kind], API), 'utf8').trim();
}

const isKind = (kind: string): kind is Kind => kind === 'conversation' || kind === 'change_sentence';

/** Položka, kterou jde posoudit: známý druh, tvrzení a text. Věta, která nevznikla, posoudit nejde. */
export function judgeable(item: ExportItem): boolean {
  return isKind(item.kind) && item.claims.length > 0 && item.text.some((text) => text.trim() !== '');
}

function record(value: unknown): Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

/** Proměnné testu: co soudce dostane, plus druh a tvrzení pro obal soudce. */
export function judgeVars(item: ExportItem, texts: Record<Kind, string>): Record<string, unknown> {
  const kind = item.kind as Kind;
  const base = { item_id: item.id, kind, claims: item.claims, instructions: texts[kind], text: item.text.join('\n\n') };
  if (kind === 'conversation') {
    const data = { claim: item.claims[0], conversation: record(item.context).conversation ?? [] };

    return { ...base, judge_input: JSON.stringify(data, null, 4) };
  }
  const numbered = item.claims.map((text, claim) => ({ claim, text }));

  return {
    ...base,
    judge_context: JSON.stringify({ claims: numbered, sentence_data: item.context }),
    judge_input: `Věta: ${JSON.stringify(item.text[0])}`,
  };
}

export function buildSuite(document: ExportDocument, judge: ApiProvider): EvaluateTestSuite {
  if (document.format_version !== 1) {
    throw new Error(`Neznámá verze exportu ${String(document.format_version)}, soudce čte jen format_version 1.`);
  }
  const texts: Record<Kind, string> = { conversation: instructions('conversation'), change_sentence: instructions('change_sentence') };
  const tests: TestCase[] = document.items.filter(judgeable).map((item) => ({
    description: item.id,
    vars: judgeVars(item, texts),
    options: { rubricPrompt: RUBRIC_PROMPTS[item.kind as Kind] },
    assert: [{ type: 'llm-rubric', value: item.claims.join('\n') }],
  }));

  return {
    description: 'Soudce Sol nad exportem evalů (#566)',
    prompts: ['{{ text }}'],
    providers: ['echo'],
    defaultTest: { options: { provider: judge } },
    tests,
  };
}
