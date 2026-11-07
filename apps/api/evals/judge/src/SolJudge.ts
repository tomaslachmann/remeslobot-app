import { loadApiProvider } from 'promptfoo';
import type { ApiProvider, CallApiContextParams, ProviderResponse } from 'promptfoo';
import { readConversation, readSentence, type Judged } from './verdicts.ts';

/**
 * Soudce evalů (ADR 0045, #566): tenký obal kolem `openai:responses:gpt-6-sol` na úsilí `medium`.
 * Model a úsilí jsou pevně tady, ne v datech. Sol dostane naše instrukce (`rubricPrompt`) a dnešní
 * schéma verdiktu podle druhu položky; obal verdikt převede na `pass`, `score`, `reason`, které
 * `llm-rubric` jedině čte (rozhodnutí zakladatele 7. 11. 2026: „Tenký TS obal soudce“).
 * `openai:responses` v promptfoo 0.125.1 `transformResponse` nemá.
 *
 * Odpověď, kterou nejde přečíst (chyba, limit útraty, nedokončená odpověď), je chyba poskytovatele:
 * promptfoo ji ohlásí jako selhání soudce bez verdiktu a shrnutí ji počítá jako „neposouzeno“.
 */

export const SOL = 'openai:responses:gpt-6-sol';

export const EFFORT = 'medium';

/** Strop výstupu na jeden verdikt, včetně úvah (`max_output_tokens`). */
export const MAX_OUTPUT_TOKENS = 8192;

export const PROVIDER_ID = 'remeslobot:sol-judge';

type Kind = 'conversation' | 'change_sentence';

const strict = (properties: Record<string, unknown>) => ({
  type: 'object',
  properties,
  required: Object.keys(properties),
  additionalProperties: false,
});

/** Schémata dnešních soudců: `JudgeCheck::schema()` a `SentenceJudge::schema()`. */
export const SCHEMAS: Record<Kind, { name: string; schema: object }> = {
  conversation: {
    name: 'judge_verdict',
    schema: strict({ verdict: { type: 'string', enum: ['holds', 'fails', 'unsure'] }, reason: { type: 'string' } }),
  },
  change_sentence: {
    name: 'change_sentence_verdicts',
    schema: strict({
      holds: { type: 'array', items: { type: 'integer' } },
      others: { type: 'array', items: strict({ claim: { type: 'integer' }, reason: { type: 'string' }, verdict: { type: 'string', enum: ['fails', 'unsure'] } }) },
      naturalness: { type: 'integer' },
    }),
  },
};

/** Volba poskytovatele Sol pro druh položky (to, co obal posílá do `loadApiProvider`). */
export function solOptions(kind: Kind) {
  const { name, schema } = SCHEMAS[kind];

  return {
    config: {
      reasoning: { effort: EFFORT },
      max_output_tokens: MAX_OUTPUT_TOKENS,
      response_format: { type: 'json_schema', name, schema, strict: true },
    },
  };
}

type Delegate = (kind: Kind) => Promise<Pick<ApiProvider, 'callApi'>>;

const realSol: Delegate = (kind) => loadApiProvider(SOL, { options: solOptions(kind) });

function parse(output: unknown): unknown {
  if (typeof output !== 'string') {
    return output;
  }
  try {
    return JSON.parse(output);
  } catch {
    return null;
  }
}

export default class SolJudge implements ApiProvider {
  private readonly delegates = new Map<Kind, Promise<Pick<ApiProvider, 'callApi'>>>();

  private readonly delegate: Delegate;

  /** `delegate` jen pro test s falešným Solem; promptfoo obal staví bez něj. */
  constructor(_options: unknown = {}, delegate: Delegate = realSol) {
    this.delegate = delegate;
  }

  id(): string {
    return PROVIDER_ID;
  }

  async callApi(prompt: string, context?: CallApiContextParams): Promise<ProviderResponse> {
    const vars = context?.vars ?? {};
    const kind = vars.kind;
    const claims = Array.isArray(vars.claims) ? vars.claims.filter((claim): claim is string => typeof claim === 'string') : [];
    if ((kind !== 'conversation' && kind !== 'change_sentence') || claims.length === 0) {
      return { error: 'Položka exportu nemá druh nebo tvrzení; soudce ji neposoudil.' };
    }
    if (!this.delegates.has(kind)) {
      this.delegates.set(kind, this.delegate(kind));
    }
    const response = await (await this.delegates.get(kind)!).callApi(prompt, context);
    const usage = { tokenUsage: response.tokenUsage, cost: response.cost };
    if (response.error) {
      return { ...usage, error: response.error };
    }
    const answer = parse(response.output);
    const judged: Judged | null = kind === 'conversation' ? readConversation(claims[0], answer) : readSentence(claims, answer);
    if (judged === null) {
      return { ...usage, error: 'Odpověď soudce nejde přečíst jako verdikt (nedokončená nebo mimo schéma).' };
    }

    return {
      ...usage,
      output: JSON.stringify({ pass: judged.pass, score: judged.score, reason: judged.reason }),
      metadata: { sol: { model: SOL, effort: EFFORT, verdicts: judged.verdicts, naturalness: judged.naturalness, cost: response.cost ?? null } },
    };
  }
}
