import { judgeProvider, providerNames } from './providers/registry.ts';
import type { JudgeProvider } from './providers/JudgeProvider.ts';

/**
 * Nastavení soudce z prostředí (`JUDGE_*`), jediné místo, kde se čte. Strop útraty a počtu posudků platí na jeden běh
 * (rozhodnutí zakladatele 15. 11. 2026): po jeho dosažení soudce další posudek nepošle.
 */
export type JudgeSettings = {
  provider: JudgeProvider;
  model: string;
  effort: string;
  /** Strop útraty na běh v USD. */
  maxCostUsd: number;
  /** Strop počtu posudků na běh; záloha, kdyby cena chyběla. */
  maxCalls: number;
};

export const DEFAULT_MAX_COST_USD = 5;

export const DEFAULT_MAX_CALLS = 500;

type Env = Record<string, string | undefined>;

function positive(text: string | undefined, fallback: number, name: string): number {
  if (!text) {
    return fallback;
  }
  const value = Number(text);
  if (!Number.isFinite(value) || value <= 0) {
    throw new Error(`${name} musí být kladné číslo, je „${text}“`);
  }

  return value;
}

/** Vyhodí chybu s důvodem, když je nastavení neplatné; volající ji ohlásí jako „neposouzeno“. */
export function judgeSettings(env: Env): JudgeSettings {
  const provider = judgeProvider(env.JUDGE_PROVIDER);
  if (provider === undefined) {
    throw new Error(`neznámý dodavatel soudce „${env.JUDGE_PROVIDER}“, platí ${providerNames().join(', ')}`);
  }

  return {
    provider,
    model: env.JUDGE_MODEL || provider.defaultModel,
    effort: env.JUDGE_EFFORT || provider.defaultEffort,
    maxCostUsd: positive(env.JUDGE_MAX_COST_USD, DEFAULT_MAX_COST_USD, 'JUDGE_MAX_COST_USD'),
    maxCalls: Math.floor(positive(env.JUDGE_MAX_CALLS, DEFAULT_MAX_CALLS, 'JUDGE_MAX_CALLS')),
  };
}
