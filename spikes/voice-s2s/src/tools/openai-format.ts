// Překladač nástrojů do tvaru OpenAI Realtime (`type: function`, `parameters`).
import { tools } from './registry.ts';

export const realtimeTools = () =>
  tools.map((tool) => ({ type: 'function', name: tool.name, description: tool.description, parameters: tool.parameters }));

/** Responses API FunctionTool; `strict: false`, protože naše schémata nemají všechna pole povinná. */
export const responsesTools = () => realtimeTools().map((tool) => ({ ...tool, strict: false }));
