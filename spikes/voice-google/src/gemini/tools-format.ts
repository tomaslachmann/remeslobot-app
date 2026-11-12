// Překladač mock nástrojů Báry (spikes/voice-s2s/src/tools) do tvaru Gemini: `functionDeclarations`
// s `parametersJsonSchema` (celé JSON Schema, i prázdné `properties`), odpověď `functionResponses`.
import type { Tool, ToolResult } from '../../../voice-s2s/src/tools/tool.ts';

export const geminiTools = (list: readonly Tool[]) => [
  { functionDeclarations: list.map((tool) => ({ name: tool.name, description: tool.description, parametersJsonSchema: tool.parameters })) },
];

export const functionResponse = (id: string, name: string, result: ToolResult) => ({ id, name, response: result });
