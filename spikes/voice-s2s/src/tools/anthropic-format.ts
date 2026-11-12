// Překladač nástrojů do tvaru Anthropic Messages API (`input_schema`).
import { tools } from './registry.ts';
import type { Tool } from './tool.ts';

export const anthropicTools = (list: readonly Tool[] = tools) => list.map((tool) => ({ name: tool.name, description: tool.description, input_schema: tool.parameters }));
