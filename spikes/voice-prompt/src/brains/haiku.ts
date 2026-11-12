// Claude Haiku 5.5 přes Messages API (bez streamu, na srovnání textu stačí): stejné nastavení jako
// anthropicBrain ve voice-s2s (verze API, thinking disabled, effort low, max_tokens, ceny), mock nástroje.
import { secret } from '../../../voice-latency/src/config/env.ts';
import { settings as latency } from '../../../voice-latency/src/config/settings.ts';
import { anthropicCostUsd } from '../../../voice-s2s/src/brains/anthropic/cost.ts';
import { settings } from '../../../voice-s2s/src/config/settings.ts';
import { anthropicTools } from '../../../voice-s2s/src/tools/anthropic-format.ts';
import type { Turn } from '../turns/turns.ts';
import { MAX_ROUNDS, runMockTool, toolList, type Answer, type Brain } from './brain.ts';

const MODEL = 'claude-haiku-5-5';
type Block = { type: string; [key: string]: unknown };
type Message = { role: 'user' | 'assistant'; content: Block[] | string };

function messagesOf(turn: Turn): Message[] {
  const messages: Message[] = turn.history.flatMap((exchange): Message[] => [
    { role: 'user', content: exchange.caller },
    { role: 'assistant', content: exchange.bara },
  ]);
  messages.push({ role: 'user', content: turn.caller });
  if (turn.injected) {
    messages.push({ role: 'assistant', content: [{ type: 'tool_use', id: 'toolu_injected', name: turn.injected.name, input: turn.injected.arguments }] });
    messages.push({ role: 'user', content: [{ type: 'tool_result', tool_use_id: 'toolu_injected', content: JSON.stringify(turn.injected.output) }] });
  }
  return messages;
}

export function haikuBrain(): Brain {
  const brain = settings.anthropicBrains[MODEL]!;
  return {
    name: 'haiku',
    async answer(turn, instructions): Promise<Answer> {
      const messages = messagesOf(turn);
      const said: string[] = [];
      const tools: string[] = [];
      let costUsd = 0;
      for (let round = 0; round < MAX_ROUNDS; round++) {
        const response = await fetch('https://api.anthropic.com/v1/messages', {
          method: 'POST',
          headers: { 'x-api-key': secret('ANTHROPIC_API_KEY'), 'anthropic-version': latency.anthropic.version, 'content-type': 'application/json' },
          body: JSON.stringify({
            model: MODEL,
            max_tokens: settings.backendMaxTokens,
            system: [{ type: 'text', text: instructions, cache_control: { type: 'ephemeral' } }],
            messages,
            tools: anthropicTools(toolList(turn)),
            thinking: { type: brain.thinking },
            output_config: { effort: 'low' },
          }),
        });
        if (!response.ok) throw new Error(`Anthropic HTTP ${response.status}: ${(await response.text()).slice(0, 300)}`);
        const result = (await response.json()) as { content: Block[]; usage: Parameters<typeof anthropicCostUsd>[1] };
        const usage = result.usage;
        costUsd += anthropicCostUsd(brain.usdPerMillion, { ...usage, cache_read_input_tokens: usage.cache_read_input_tokens ?? 0, cache_creation_input_tokens: usage.cache_creation_input_tokens ?? 0 });
        said.push(...result.content.filter((block) => block.type === 'text').map((block) => String(block.text).trim()));
        const calls = result.content.filter((block) => block.type === 'tool_use');
        if (calls.length === 0) break;
        messages.push({ role: 'assistant', content: result.content });
        messages.push({
          role: 'user',
          content: calls.map((call) => {
            tools.push(String(call.name));
            return { type: 'tool_result', tool_use_id: String(call.id), content: JSON.stringify(runMockTool(turn, String(call.name), (call.input ?? {}) as Record<string, unknown>)) };
          }),
        });
      }
      return { text: said.filter(Boolean).join(' '), tools, costUsd };
    },
    close() {},
  };
}
