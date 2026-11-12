// WebSocket URL na OpenAI podle regionu hovoru (`?region=eu|global`, výchozí global).
import { settings } from '../config/settings.ts';
import type { OptionOf } from '../modes/mode.ts';

export function openAiUrl(option: OptionOf, path: string): string {
  const region = option('region') ?? 'global';
  const host = settings.openAiHosts[region];
  if (host === undefined) throw new Error(`Neznámý region ${region} (${Object.keys(settings.openAiHosts).join(', ')})`);
  return `wss://${host}${path}`;
}

/** Tracing Realtime není podle guides/your-data v souladu s EU data residency, proto jen mimo EU. */
export const tracingAllowed = (option: OptionOf): boolean => (option('region') ?? 'global') === 'global';
