import { MAX_OUTPUT_TOKENS, type JudgeProvider } from '../JudgeProvider.ts';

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
