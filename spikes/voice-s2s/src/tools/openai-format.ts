// Překladač nástrojů do tvaru OpenAI Realtime (`type: function`, `parameters`).
import { tools } from './registry.ts';
import type { Tool } from './tool.ts';

export const realtimeTools = (list: readonly Tool[] = tools) =>
  list.map((tool) => ({ type: 'function', name: tool.name, description: tool.description, parameters: tool.parameters }));

/** Responses API FunctionTool; `strict: false`, protože naše schémata nemají všechna pole povinná. */
export const responsesTools = (list: readonly Tool[] = tools) => realtimeTools(list).map((tool) => ({ ...tool, strict: false }));
