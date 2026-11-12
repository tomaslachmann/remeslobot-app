// WebSocket URL na OpenAI podle regionu hovoru (`?region=eu|global`, výchozí global).
import { settings } from '../config/settings.ts';
import type { CallContext } from '../modes/mode.ts';

export function openAiUrl(context: CallContext, path: string): string {
  const region = context.option('region') ?? 'global';
  const host = settings.openAiHosts[region];
  if (host === undefined) throw new Error(`Neznámý region ${region} (${Object.keys(settings.openAiHosts).join(', ')})`);
  return `wss://${host}${path}`;
}

/** Tracing Realtime není podle guides/your-data v souladu s EU data residency, proto jen mimo EU. */
export const tracingAllowed = (context: CallContext): boolean => (context.option('region') ?? 'global') === 'global';
