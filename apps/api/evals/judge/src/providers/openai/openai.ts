import { MAX_OUTPUT_TOKENS, type JudgeProvider } from '../JudgeProvider.ts';

/** Soudce Sol (ADR 0045): `openai:responses` na úsilí `medium`. `transformResponse` promptfoo 0.125.1 nemá, verdikt čte obal. */
export const openai: JudgeProvider = {
  name: 'openai',
  label: 'OpenAI',
  keyVariable: 'OPENAI_API_KEY',
  defaultModel: 'gpt-6.1-sol',
  defaultEffort: 'medium',
  promptfooId: (model) => `openai:responses:${model}`,
  prompt: (raw) => raw,
  options(kind, effort) {
    const { name, schema } = kind.schema;

    return {
      config: {
        reasoning: { effort },
        max_output_tokens: MAX_OUTPUT_TOKENS,
        response_format: { type: 'json_schema', name, schema, strict: true },
      },
    };
  },
};
