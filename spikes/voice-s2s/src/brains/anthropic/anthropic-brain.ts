// Mozek přes Anthropic Messages API se streamem jako režim model ve spikes/voice-latency (verze API,
// úsilí `?effort=` nebo low, nejmenší přemýšlení modelu) plus mock nástroje a cache promptu: systém
// a poslední zpráva nesou `cache_control`, takže další kolo čte předchozí prefix z cache.
import { secret } from '../../../../voice-latency/src/config/env.ts';
import { settings as latency } from '../../../../voice-latency/src/config/settings.ts';
import { settings } from '../../config/settings.ts';
import { anthropicTools } from '../../tools/anthropic-format.ts';
import { runTool } from '../../tools/registry.ts';
import type { Brain, BrainSetup, BrainSink } from '../brain.ts';
import { anthropicCostUsd } from './cost.ts';
import { readMessageStream, type Block } from './message-stream.ts';

type Message = { role: 'user' | 'assistant'; content: Block[] };

/** Kopie zpráv s jedním `cache_control` na posledním bloku poslední zprávy (předchozí prefix z cache). */
const withCacheBreakpoint = (messages: readonly Message[]): Message[] =>
  messages.map((message, index) =>
    index < messages.length - 1
      ? message
      : { ...message, content: message.content.map((block, at) => (at === message.content.length - 1 ? { ...block, cache_control: { type: 'ephemeral' } } : block)) },
  );

export function anthropicBrain(model: string, { system, tools, effort, context }: BrainSetup): Brain {
  const brain = settings.anthropicBrains[model];
  if (brain === undefined) throw new Error(`Chybí nastavení mozku ${model}`);
  const messages: Message[] = [];

  async function round(round: number, sink: BrainSink, signal: AbortSignal): Promise<Block[]> {
    const startedAt = Date.now();
    const response = await fetch('https://api.anthropic.com/v1/messages', {
      method: 'POST',
      signal,
      headers: {
        'x-api-key': secret('ANTHROPIC_API_KEY'),
        'anthropic-version': latency.anthropic.version,
        'content-type': 'application/json',
        accept: 'text/event-stream',
      },
      body: JSON.stringify({
        model,
        max_tokens: settings.backendMaxTokens,
        stream: true,
        system: [{ type: 'text', text: system, cache_control: { type: 'ephemeral' } }],
        messages: withCacheBreakpoint(messages),
        tools: anthropicTools(tools),
        thinking: { type: brain!.thinking },
        output_config: { effort: effort ?? 'low' },
      }),
    });
    if (!response.ok || response.body === null) throw new Error(`Anthropic HTTP ${response.status}: ${(await response.text()).slice(0, 300)}`);
    let firstTextAt: number | null = null;
    const result = await readMessageStream(response.body, (delta) => {
      firstTextAt ??= Date.now();
      sink.text(delta, round);
    });
    sink.roundDone(round);
    context.journal.write({
      type: 'backend',
      call: context.call,
      mode: context.mode,
      provider: 'anthropic',
      model,
      round,
      effort: effort ?? 'low',
      usage: result.usage,
      cost_usd: anthropicCostUsd(brain!.usdPerMillion, result.usage),
      first_text_ms: firstTextAt && firstTextAt - startedAt,
      tools: result.blocks.filter((block) => block.type === 'tool_use').map((block) => block.name),
      stop_reason: result.stopReason,
    });
    return result.blocks;
  }

  return {
    model,
    async turn(userText, sink, signal) {
      messages.push({ role: 'user', content: [{ type: 'text', text: userText }] });
      for (let index = 0; index < settings.backendMaxToolRounds; index++) {
        const blocks = await round(index, sink, signal);
        if (blocks.length > 0) messages.push({ role: 'assistant', content: blocks });
        const calls = blocks.filter((block) => block.type === 'tool_use');
        if (calls.length === 0) return;
        messages.push({
          role: 'user',
          content: calls.map((call) => ({
            type: 'tool_result',
            tool_use_id: call.id,
            content: JSON.stringify(runTool(String(call.name), (call.input ?? {}) as Record<string, unknown>, context)),
          })),
        });
      }
    },
  };
}
