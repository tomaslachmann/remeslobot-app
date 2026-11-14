// Překladač nástrojů do tvaru OpenAI Realtime (`type: function`, `parameters`).
import { tools } from './registry.ts';
import type { ToolDefinition } from './session/tool-session.ts';

export const realtimeTools = (list: readonly ToolDefinition[] = tools) =>
  list.map((tool) => ({ type: 'function', name: tool.name, description: tool.description, parameters: tool.parameters }));

/** Responses API FunctionTool; `strict: false`, protože naše schémata nemají všechna pole povinná. */
export const responsesTools = (list: readonly ToolDefinition[] = tools) => realtimeTools(list).map((tool) => ({ ...tool, strict: false }));
