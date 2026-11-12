// Společný tvar mozku pro srovnání: jeden tah = text, který by Bára řekla (všechna kola i s větou před
// nástrojem), volané nástroje a cena v USD. Mock nástroje voice-s2s se spouští beze změny.
import { toolsFor } from '../../../voice-s2s/src/tools/registry.ts';
import type { Tool } from '../../../voice-s2s/src/tools/tool.ts';
import type { Turn } from '../turns/turns.ts';

export type Answer = { text: string; tools: string[]; costUsd: number };
export type Brain = { name: string; answer(turn: Turn, instructions: string): Promise<Answer>; close(): void };

export const MAX_ROUNDS = 3;

export const toolList = (turn: Turn): readonly Tool[] => toolsFor(turn.tools);

export function runMockTool(turn: Turn, name: string, input: Record<string, unknown>): Record<string, unknown> {
  const tool = toolsFor('customer').find((candidate) => candidate.name === name);
  if (tool === undefined) return { error: `neznámý nástroj ${name}` };
  return tool.run(input, { call: `prompt-${turn.id}`, hangUp: () => undefined });
}
