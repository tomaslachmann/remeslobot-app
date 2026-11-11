// Překladač nástrojů do tvaru Anthropic Messages API (`input_schema`).
import { tools } from './registry.ts';

export const anthropicTools = () => tools.map((tool) => ({ name: tool.name, description: tool.description, input_schema: tool.parameters }));
