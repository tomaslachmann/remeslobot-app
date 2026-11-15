import { isRecord } from '../../record.ts';
import { MAX_OUTPUT_TOKENS, type JudgeProvider } from '../JudgeProvider.ts';

/**
 * Promptfoo u Anthropicu (0.125.1, `parseMessages`) bere jen PRVNÍ zprávu `system`; další tiše zahodí. Věta o změnách
 * má dvě (instrukce a data s tvrzeními), soudce proto data nikdy neviděl a vracel prázdné pole verdiktů (#1097). Všechny
 * zprávy `system` se proto sloučí do jedné jako samostatné textové bloky ve stejném pořadí; zbytek promptu se nemění.
 */
export function mergeSystemMessages(raw: string): string {
  let messages: unknown;
  try {
    messages = JSON.parse(raw);
  } catch {
    return raw;
  }
  if (!Array.isArray(messages)) {
    return raw;
  }
  const isSystem = (message: unknown) => isRecord(message) && message.role === 'system';
  const system = messages.filter(isSystem) as Record<string, unknown>[];
  if (system.length < 2) {
    return raw;
  }
  const blocks = system.flatMap((message) => (Array.isArray(message.content) ? message.content : [{ type: 'text', text: String(message.content) }]));

  return JSON.stringify([{ role: 'system', content: blocks }, ...messages.filter((message) => !isSystem(message))]);
}

/**
 * Soudce Opus 5.5 na Anthropicu (ADR 0045, dodatek). Přemýšlení je u modelu stále zapnuté a řídí ho jen `effort`
 * (výchozí `medium`), proto ho nenastavujeme; vynucený `tool_choice` model odmítá, verdikt proto jde přes
 * strukturovaný výstup `output_config.format`. Cenu ($4 / $20 za milion tokenů) počítá promptfoo ze skutečného `usage`.
 */
export const anthropic: JudgeProvider = {
  name: 'anthropic',
  label: 'Anthropic',
  keyVariable: 'ANTHROPIC_API_KEY',
  defaultModel: 'claude-opus-5-5',
  defaultEffort: 'medium',
  promptfooId: (model) => `anthropic:messages:${model}`,
  prompt: mergeSystemMessages,
  options(kind, effort) {
    return {
      config: {
        effort,
        max_tokens: MAX_OUTPUT_TOKENS,
        output_format: { type: 'json_schema', schema: kind.schema.schema },
      },
    };
  },
};
