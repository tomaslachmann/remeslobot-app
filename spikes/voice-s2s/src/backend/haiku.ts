// Claude Haiku 5.5 jako mozek: Messages API se stejnými parametry jako režim model ve spikes/voice-latency
// (verze API, bez přemýšlení, úsilí low) plus mockované nástroje; vyšší strop tokenů kvůli voláním nástrojů. Bez streamu: výsledek jde dál celý,
// proto jen pro režim voice (Realtime „řekni přesně“ potřebuje celý text). Streamované mozky jsou v src/brains. Smyčka nástrojů nejvýš backendMaxToolRounds kol.
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { secret } from '../../../voice-latency/src/config/env.ts';
import { settings as latency } from '../../../voice-latency/src/config/settings.ts';
import { settings } from '../config/settings.ts';
import { anthropicTools } from '../tools/anthropic-format.ts';
import { runTool } from '../tools/registry.ts';
import type { ToolContext } from '../tools/tool.ts';
import { backendPrompt } from './prompt.ts';

export type BackendReply = {
  text: string;
  inputTokens: number;
  outputTokens: number;
  rounds: number;
  toolCalls: string[];
  stopReasons: string[];
};

type Block = { type: string; text?: string; id?: string; name?: string; input?: Record<string, unknown> };
type Message = { role: 'user' | 'assistant'; content: string | Block[] | Record<string, unknown>[] };

async function createMessage(messages: readonly Message[]): Promise<{ content: Block[]; stop_reason: string; usage: any }> {
  const response = await fetch('https://api.anthropic.com/v1/messages', {
    method: 'POST',
    headers: {
      'x-api-key': secret('ANTHROPIC_API_KEY'),
      'anthropic-version': latency.anthropic.version,
      'content-type': 'application/json',
    },
    body: JSON.stringify({
      model: latency.anthropic.model,
      max_tokens: settings.backendMaxTokens,
      system: backendPrompt,
      messages,
      tools: anthropicTools(),
      thinking: { type: 'disabled' },
      output_config: { effort: 'low' },
    }),
  });
  if (!response.ok) throw new Error(`Anthropic HTTP ${response.status}: ${(await response.text()).slice(0, 300)}`);
  return (await response.json()) as { content: Block[]; stop_reason: string; usage: any };
}

export async function askHaiku(
  transcript: string,
  context: ToolContext & { journal: Journal; mode: string },
): Promise<BackendReply> {
  const messages: Message[] = [{ role: 'user', content: `Přepis hovoru (může mít chyby):\n${transcript}` }];
  const reply: BackendReply = { text: '', inputTokens: 0, outputTokens: 0, rounds: 0, toolCalls: [], stopReasons: [] };
  const spoken: string[] = [];
  for (let round = 0; round < settings.backendMaxToolRounds; round++) {
    const message = await createMessage(messages);
    reply.rounds++;
    reply.stopReasons.push(message.stop_reason);
    reply.inputTokens += message.usage?.input_tokens ?? 0;
    reply.outputTokens += message.usage?.output_tokens ?? 0;
    const text = message.content.filter((block) => block.type === 'text').map((block) => block.text ?? '').join('').trim();
    if (text !== '') spoken.push(text);
    const calls = message.content.filter((block) => block.type === 'tool_use');
    if (message.stop_reason !== 'tool_use' || calls.length === 0) break;
    messages.push({ role: 'assistant', content: message.content });
    messages.push({
      role: 'user',
      content: calls.map((call) => {
        reply.toolCalls.push(call.name ?? '?');
        const result = runTool(call.name ?? '', call.input ?? {}, context);
        return { type: 'tool_result', tool_use_id: call.id, content: JSON.stringify(result) };
      }),
    });
  }
  // Text před voláním nástroje bývá komentář („zapíšu si…“); volajícímu jde poslední odpověď.
  reply.text = spoken.at(-1) ?? '';
  return reply;
}

export const haikuCostUsd = (reply: Pick<BackendReply, 'inputTokens' | 'outputTokens'>): number =>
  (reply.inputTokens * settings.haikuUsdPerMillion.input + reply.outputTokens * settings.haikuUsdPerMillion.output) / 1e6;
