import type { JudgeProvider } from './JudgeProvider.ts';
import { anthropic } from './anthropic/anthropic.ts';
import { openai } from './openai/openai.ts';

const PROVIDERS = new Map<string, JudgeProvider>([anthropic, openai].map((provider) => [provider.name, provider]));

/** Výchozí dodavatel soudce (rozhodnutí zakladatele 15. 11. 2026). */
export const DEFAULT_PROVIDER = anthropic.name;

/** Proměnné s klíči všech dodavatelů, třeba k odstranění z prostředí procesů, které je nepotřebují. */
export const judgeKeyVariables = (): string[] => [...PROVIDERS.values()].map((provider) => provider.keyVariable);

export const providerNames = (): string[] => [...PROVIDERS.keys()];

/** Dodavatel podle jména; prázdné jméno = výchozí. `undefined` = neznámý. */
export function judgeProvider(name: string | undefined): JudgeProvider | undefined {
  return PROVIDERS.get(name || DEFAULT_PROVIDER);
}
