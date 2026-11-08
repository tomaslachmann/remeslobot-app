import { record } from '../record.ts';
import { oldJudgeOfSchema } from './oldJudges/registry.ts';

/**
 * Skutečná útrata starých soudců z `*.model-calls.json`, včetně běhu přerušeného rozpočtem. Soudce se
 * pozná podle schématu odpovědi: simulovaný zákazník má stejný účel `eval`, ale jiné schéma.
 */

export type JudgeSpend = { calls: number; models: string[]; microusd: number | null };

/** Volání z `*.model-calls.json` po bězích. */
export function callsOf(modelCalls: unknown): Record<string, unknown>[] {
  const runs: unknown[] = Array.isArray(record(modelCalls).runs) ? (record(modelCalls).runs as unknown[]) : [];

  return runs.flatMap((run) => {
    const calls: unknown = record(run).model_calls;

    return Array.isArray(calls) ? calls.map(record) : [];
  });
}

export const schemaOf = (call: Record<string, unknown>): unknown => record(record(call.request).output_schema).name;

/** Útrata po jménech starých soudců. Volání bez ceny udělá ze součtu `null`, ne podhodnocené číslo. */
export function judgeSpend(modelCalls: unknown): Map<string, JudgeSpend> {
  const spend = new Map<string, JudgeSpend>();
  for (const call of callsOf(modelCalls)) {
    const judge = oldJudgeOfSchema(schemaOf(call));
    if (judge !== undefined) {
      const known = spend.get(judge.name) ?? { calls: 0, models: [], microusd: 0 };
      const model = String(call.model);
      spend.set(judge.name, {
        calls: known.calls + 1,
        models: known.models.includes(model) ? known.models : [...known.models, model],
        microusd: known.microusd === null || typeof call.cost_microusd !== 'number' ? null : known.microusd + call.cost_microusd,
      });
    }
  }

  return spend;
}
