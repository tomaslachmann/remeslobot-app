// Mozek GPT Luna přes OpenAI Responses API se streamem: stejné nastavení jako backend režimu live-oai
// (model, úsilí uvažování, strop výstupu), mock nástroje jako function tools, historie jako vstupní položky.
// `store` podle OPENAI_STORE (logy na platform.openai.com), `prompt_cache_key` = hovor (cache prefixu).
// Požadavek i výsledné `response.completed` jdou do lokálního logu provozu (z něj report bere cenu).
import { settings } from '../../config/settings.ts';
import { openAiKey } from '../../openai/key.ts';
import { logEvent, logHttp } from '../../openai/traffic/traffic-log.ts';
import { responsesCostUsd } from '../../modes/live/responses/cost.ts';
import { responsesTools } from '../../tools/openai-format.ts';
import { parseArguments, runTool } from '../../tools/registry.ts';
import type { Brain, BrainSetup, BrainSink } from '../brain.ts';
import { sseEvents } from '../sse.ts';

type Item = Record<string, unknown>;
const url = `https://${settings.openAiHosts.global}/v1/responses`;

export function lunaBrain({ system, tools, effort, context }: BrainSetup): Brain {
  const model = settings.responsesBackend.model;
  const input: Item[] = [];
  const tag = { call: context.call, mode: context.mode };

  async function round(round: number, sink: BrainSink, signal: AbortSignal): Promise<Item[]> {
    const startedAt = Date.now();
    const body = {
      model,
      instructions: system,
      input,
      tools: responsesTools(tools),
      tool_choice: 'auto',
      parallel_tool_calls: false,
      reasoning: { effort: effort ?? settings.responsesBackend.reasoningEffort },
      max_output_tokens: settings.responsesBackend.maxOutputTokens,
      stream: true,
      store: settings.openAiStore,
      prompt_cache_key: context.call,
    };
    logHttp(tag, 'out', { method: 'POST', url, body });
    const response = await fetch(url, {
      method: 'POST',
      signal,
      headers: { Authorization: `Bearer ${openAiKey()}`, 'content-type': 'application/json' },
      body: JSON.stringify(body),
    });
    if (!response.ok || response.body === null) {
      const error = await response.text();
      logHttp(tag, 'in', { url, status: response.status, body: error });
      throw new Error(`Responses HTTP ${response.status}: ${error.slice(0, 300)}`);
    }
    const output: Item[] = [];
    let firstTextAt: number | null = null;
    let completed: any = null;
    for await (const event of sseEvents(response.body)) {
      if (event.type === 'response.output_text.delta') {
        firstTextAt ??= Date.now();
        sink.text(String(event.delta ?? ''), round);
      }
      if (event.type === 'response.output_item.done') output.push(event.item as Item);
      if (event.type === 'response.completed' || event.type === 'response.incomplete' || event.type === 'response.failed') {
        completed = event.response;
        logEvent(tag, 'in', { type: 'response.completed', response: event.response });
      }
    }
    sink.roundDone(round);
    context.journal.write({
      type: 'backend',
      call: context.call,
      mode: context.mode,
      provider: 'openai',
      model,
      round,
      effort: effort ?? settings.responsesBackend.reasoningEffort,
      usage: completed?.usage,
      cached_tokens: completed?.usage?.input_tokens_details?.cached_tokens ?? 0,
      cost_usd: responsesCostUsd(model, completed?.usage),
      first_text_ms: firstTextAt && firstTextAt - startedAt,
      tools: output.filter((item) => item.type === 'function_call').map((item) => item.name),
      status: completed?.status,
    });
    return output;
  }

  return {
    model,
    async turn(userText, sink, signal) {
      input.push({ role: 'user', content: userText });
      for (let index = 0; index < settings.backendMaxToolRounds; index++) {
        const output = await round(index, sink, signal);
        // Bez store se položky uvažování vracet nedají (chybí šifrovaný obsah); text a volání ano.
        input.push(...output.filter((item) => item.type !== 'reasoning'));
        const calls = output.filter((item) => item.type === 'function_call');
        if (calls.length === 0) return;
        for (const call of calls) {
          const result = runTool(String(call.name), parseArguments(call.arguments), context);
          input.push({ type: 'function_call_output', call_id: call.call_id, output: JSON.stringify(result) });
        }
      }
    },
  };
}
