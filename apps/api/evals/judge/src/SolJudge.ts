import { loadApiProvider } from 'promptfoo';
import type { ApiProvider, CallApiContextParams, CallApiOptionsParams, ProviderResponse } from 'promptfoo';
import type { JudgeKind } from './kinds/JudgeKind.ts';
import { judgeKind } from './kinds/registry.ts';
import { providerError } from './redact.ts';

/**
 * Soudce evalů (ADR 0045, #566): tenký obal kolem `openai:responses:gpt-6.1-sol` na úsilí `medium`.
 * Model a úsilí jsou pevně tady, ne v datech. Sol dostane naše instrukce (`rubricPrompt`) a dnešní
 * schéma verdiktu podle druhu položky; obal verdikt převede na `pass`, `score`, `reason`, které
 * `llm-rubric` jedině čte (rozhodnutí zakladatele 7. 11. 2026: „Tenký TS obal soudce“).
 * `openai:responses` v promptfoo 0.125.1 `transformResponse` nemá.
 *
 * Odpověď, kterou nejde přečíst (chyba, limit útraty, nedokončená odpověď), je chyba poskytovatele:
 * promptfoo ji ohlásí jako selhání soudce bez verdiktu a shrnutí ji počítá jako „neposouzeno“.
 * Útratu sčítá obal u každé odpovědi, i nedokončené: ta se platí, i když verdikt nenese.
 */

export const MODEL = 'gpt-6.1-sol';

export const SOL = `openai:responses:${MODEL}`;

export const EFFORT = 'medium';

/** Strop výstupu na jeden verdikt, včetně úvah (`max_output_tokens`). */
export const MAX_OUTPUT_TOKENS = 8192;

export const PROVIDER_ID = 'remeslobot:sol-judge';

/** Volba poskytovatele Sol pro druh položky (to, co obal posílá do `loadApiProvider`). */
export function solOptions(kind: JudgeKind) {
  const { name, schema } = kind.schema;

  return {
    config: {
      reasoning: { effort: EFFORT },
      max_output_tokens: MAX_OUTPUT_TOKENS,
      response_format: { type: 'json_schema', name, schema, strict: true },
    },
  };
}

type Delegate = (kind: JudgeKind) => Promise<Pick<ApiProvider, 'callApi'>>;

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
  private readonly delegates = new Map<string, Promise<Pick<ApiProvider, 'callApi'>>>();

  private readonly delegate: Delegate;

  private cost = 0;

  private costKnown = true;

  /** `delegate` jen pro test s falešným Solem; promptfoo obal staví bez něj. */
  constructor(_options: unknown = {}, delegate: Delegate = realSol) {
    this.delegate = delegate;
  }

  id(): string {
    return PROVIDER_ID;
  }

  /** Útrata všech odpovědí v USD. `null` = aspoň jedna cenu nenesla, součet by byl podhodnocený. */
  spend(): number | null {
    return this.costKnown ? this.cost : null;
  }

  async callApi(prompt: string, context?: CallApiContextParams, options?: CallApiOptionsParams): Promise<ProviderResponse> {
    const vars = context?.vars ?? {};
    const kind = judgeKind(vars.kind);
    const claims = Array.isArray(vars.claims) ? vars.claims.filter((claim): claim is string => typeof claim === 'string') : [];
    if (kind === undefined || claims.length === 0) {
      return { error: 'Položka exportu nemá známý druh nebo tvrzení; soudce ji neposoudil.' };
    }
    const response = await this.ask(kind, prompt, context, options);
    const usage = { ...(response.tokenUsage && { tokenUsage: response.tokenUsage }), ...(response.cost !== undefined && { cost: response.cost }) };
    if (response.error) {
      return { ...usage, error: providerError(response.error, response.metadata) };
    }
    const judged = kind.read(claims, parse(response.output));
    if (judged === null) {
      return { ...usage, error: 'Odpověď soudce nejde přečíst jako verdikt (nedokončená nebo mimo schéma).' };
    }

    return {
      ...usage,
      output: JSON.stringify({ pass: judged.pass, score: judged.score, reason: judged.reason }),
      metadata: { sol: { model: SOL, effort: EFFORT, verdicts: judged.verdicts, naturalness: judged.naturalness, cost: response.cost ?? null } },
    };
  }

  private async ask(kind: JudgeKind, prompt: string, context?: CallApiContextParams, options?: CallApiOptionsParams): Promise<ProviderResponse> {
    if (!this.delegates.has(kind.name)) {
      this.delegates.set(kind.name, this.delegate(kind));
    }
    try {
      const response = await (await this.delegates.get(kind.name)!).callApi(prompt, context, options);
      this.add(response.cost);

      return response;
    } catch (error) {
      // Přerušené volání mohlo být zaplacené, cenu už nikdo neřekne.
      this.add(undefined);
      throw error;
    }
  }

  private add(cost: number | undefined): void {
    if (typeof cost === 'number') {
      this.cost += cost;
    } else {
      this.costKnown = false;
    }
  }
}
