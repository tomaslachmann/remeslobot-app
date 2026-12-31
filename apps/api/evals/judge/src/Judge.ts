import { loadApiProvider } from 'promptfoo';
import type { ApiProvider, CallApiContextParams, CallApiOptionsParams, ProviderResponse } from 'promptfoo';
import type { JudgeKind } from './kinds/JudgeKind.ts';
import { judgeKind } from './kinds/registry.ts';
import { providerError, redact } from './redact.ts';
import { judgeSettings, type JudgeSettings } from './settings.ts';

/**
 * Soudce evalů (ADR 0045, #566, #1097): tenký obal kolem poskytovatele promptfoo zvoleného dodavatele
 * (`providers/`, výchozí Opus 5.5 na Anthropicu). Model, úsilí a stropy jsou v `settings.ts`, ne v datech.
 * Soudce dostane naše instrukce (`rubricPrompt`) a schéma verdiktu podle druhu položky; obal verdikt převede
 * na `pass`, `score`, `reason`, které `llm-rubric` jedině čte (rozhodnutí zakladatele 7. 11. 2026: „Tenký TS obal soudce“).
 *
 * Odpověď, kterou nejde přečíst (chyba, limit útraty, nedokončená odpověď), je chyba poskytovatele:
 * promptfoo ji ohlásí jako selhání soudce bez verdiktu a shrnutí ji počítá jako „neposouzeno“.
 * Útratu sčítá obal u každé odpovědi, i nedokončené: ta se platí, i když verdikt nenese.
 *
 * Tvrdý strop na běh se kontroluje před každým posudkem, ne až po běhu: po překročení útraty nebo počtu posudků
 * další posudek nevznikne (vrátí chybu bez volání modelu). Posudky, které už běží souběžně, se doplatí.
 * Úspěšná odpověď bez ceny (nebo zahozené volání) běh zastaví stejně: bez ceny se strop útraty hlídat nedá.
 */

export const PROVIDER_ID = 'remeslobot:judge';

/** Částka do souhrnu: pod 1 USD na čtyři místa, aby malý strop nevyšel jako „0.00“. */
const money = (amount: number) => amount.toFixed(amount < 1 ? 4 : 2);

export type Delegate = (kind: JudgeKind) => Promise<Pick<ApiProvider, 'callApi'>>;

const realDelegate = (settings: JudgeSettings): Delegate => async (kind) => {
  const provider = await loadApiProvider(settings.provider.promptfooId(settings.model), { options: settings.provider.options(kind, settings.effort) });

  return { callApi: (prompt, context, options) => provider.callApi(settings.provider.prompt(prompt), context, options) };
};

/** Surová odpověď soudce do ladění (artefakt, chyba): bez klíčů, nejvýš 4000 znaků. */
const rawAnswer = (output: unknown) => redact(typeof output === 'string' ? output : JSON.stringify(output) ?? '').slice(0, 4000);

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

export default class Judge implements ApiProvider {
  readonly settings: JudgeSettings;

  private readonly delegates = new Map<string, Promise<Pick<ApiProvider, 'callApi'>>>();

  private readonly delegate: Delegate;

  private cost = 0;

  private costKnown = true;

  private calls = 0;

  private stopped: string | null = null;

  /** `delegate` jen pro test s falešným poskytovatelem; promptfoo obal staví bez něj. */
  constructor(settings: JudgeSettings = judgeSettings(process.env), delegate: Delegate = realDelegate(settings)) {
    this.settings = settings;
    this.delegate = delegate;
  }

  id(): string {
    return PROVIDER_ID;
  }

  /** Útrata všech odpovědí v USD. `null` = aspoň jedna cenu nenesla, součet by byl podhodnocený. */
  spend(): number | null {
    return this.costKnown ? this.cost : null;
  }

  /** Řádek do souhrnu běhu: kdo soudil, kolik to stálo a jestli zabral strop. */
  summaryLine(): string {
    const { provider, model, maxCostUsd, maxCalls } = this.settings;
    const spend = this.spend();
    const base = `Soudce: ${provider.name} ${model}, posudků ${this.calls} z ${maxCalls}, útrata ${spend === null ? 'neznámá' : money(spend)} z limitu ${money(maxCostUsd)} USD.`;

    return this.stopped === null ? base : `${base} **Limit běhu dosažen** (${this.stopped}): zbylé položky jsou neposouzené, nic dalšího se neposlalo.`;
  }

  async callApi(prompt: string, context?: CallApiContextParams, options?: CallApiOptionsParams): Promise<ProviderResponse> {
    const vars = context?.vars ?? {};
    const kind = judgeKind(vars.kind);
    const claims = Array.isArray(vars.claims) ? vars.claims.filter((claim): claim is string => typeof claim === 'string') : [];
    if (kind === undefined || claims.length === 0) {
      return { error: 'Položka exportu nemá známý druh nebo tvrzení; soudce ji neposoudil.' };
    }
    const limit = this.limitReached();
    if (limit !== null) {
      return { error: `Limit běhu dosažen (${limit}); položka se neposuzovala.` };
    }
    const response = await this.ask(kind, prompt, context, options);
    const usage = { ...(response.tokenUsage && { tokenUsage: response.tokenUsage }), ...(response.cost !== undefined && { cost: response.cost }) };
    if (response.error) {
      return { ...usage, error: providerError(response.error, response.metadata, this.settings.provider) };
    }
    const judged = kind.read(claims, parse(response.output), vars);
    if (judged === null) {
      return { ...usage, error: `Odpověď soudce nejde přečíst jako verdikt (nedokončená, mimo schéma, bez doslovného úryvku, nebo nepokrývá všechna tvrzení). Odpověď: ${rawAnswer(response.output)}` };
    }

    return {
      ...usage,
      output: JSON.stringify({ pass: judged.pass, score: judged.score, reason: judged.reason }),
      metadata: { judge: { provider: this.settings.provider.name, model: this.settings.model, effort: this.settings.effort, verdicts: judged.verdicts, naturalness: judged.naturalness, cost: response.cost ?? null, raw_answer: rawAnswer(response.output) } },
    };
  }

  /** Důvod, proč se další posudek nesmí poslat; `null` = strop nezabral. Jednou dosažený strop platí do konce běhu. */
  private limitReached(): string | null {
    if (this.stopped === null && this.cost >= this.settings.maxCostUsd) {
      this.stopped = `útrata ${money(this.cost)} USD z ${money(this.settings.maxCostUsd)} USD`;
    }
    if (this.stopped === null && this.calls >= this.settings.maxCalls) {
      this.stopped = `počet posudků ${this.calls} z ${this.settings.maxCalls}`;
    }

    return this.stopped;
  }

  private async ask(kind: JudgeKind, prompt: string, context?: CallApiContextParams, options?: CallApiOptionsParams): Promise<ProviderResponse> {
    this.calls += 1;
    if (!this.delegates.has(kind.name)) {
      this.delegates.set(kind.name, this.delegate(kind));
    }
    try {
      const response = await (await this.delegates.get(kind.name)!).callApi(prompt, context, options);
      this.add(response.cost, response.error === undefined);

      return response;
    } catch (error) {
      // Přerušené volání mohlo být zaplacené, cenu už nikdo neřekne.
      this.add(undefined, true);
      throw error;
    }
  }

  /** `mustPriced`: úspěšná odpověď nebo zahozené volání bez ceny zastaví běh; chyba poskytovatele bez ceny jen zneznámní součet. */
  private add(cost: number | undefined, mustPriced: boolean): void {
    if (typeof cost === 'number') {
      this.cost += cost;

      return;
    }
    this.costKnown = false;
    if (mustPriced) {
      this.stopped ??= 'cena nezjištěna, strop útraty nejde hlídat';
    }
  }
}
