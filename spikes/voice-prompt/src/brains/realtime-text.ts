// gpt-realtime-2.1 jen s textem (text in, text out, bez audia): jedno WebSocket spojení, každý tah jako
// odpověď mimo konverzaci (`conversation: "none"`, vlastní `input` a `instructions`), takže se tahy
// neovlivňují a stejné instrukce jdou z cache. Nastavení jako hybrid ve voice-s2s (reasoning low, nástroje).
import WebSocket from 'ws';
import { openAiKey } from '../../../voice-s2s/src/openai/key.ts';
import { settings } from '../../../voice-s2s/src/config/settings.ts';
import { realtimeCostUsd } from '../../../voice-s2s/src/modes/realtime/usage.ts';
import { realtimeTools } from '../../../voice-s2s/src/tools/openai-format.ts';
import type { Turn } from '../turns/turns.ts';
import { MAX_ROUNDS, runMockTool, toolList, type Answer, type Brain } from './brain.ts';

const MODEL = 'gpt-realtime-2.1';
type Item = Record<string, unknown>;

const message = (role: 'user' | 'assistant', text: string): Item => ({
  type: 'message',
  role,
  content: [{ type: role === 'user' ? 'input_text' : 'output_text', text }],
});

function itemsOf(turn: Turn): Item[] {
  const items = turn.history.flatMap((exchange) => [message('user', exchange.caller), message('assistant', exchange.bara)]);
  items.push(message('user', turn.caller));
  if (turn.injected) {
    items.push({ type: 'function_call', call_id: 'call_injected', name: turn.injected.name, arguments: JSON.stringify(turn.injected.arguments) });
    items.push({ type: 'function_call_output', call_id: 'call_injected', output: JSON.stringify(turn.injected.output) });
  }
  return items;
}

export async function realtimeTextBrain(): Promise<Brain> {
  const socket = new WebSocket(`wss://api.openai.com/v1/realtime?model=${MODEL}`, { headers: { Authorization: `Bearer ${openAiKey()}` } });
  await new Promise<void>((resolve, reject) => {
    socket.once('open', () => resolve());
    socket.once('error', reject);
  });
  let pending: { resolve(response: any): void; reject(error: Error): void } | null = null;
  socket.on('message', (raw) => {
    const event = JSON.parse(String(raw));
    if (event.type === 'error') pending?.reject(new Error(`Realtime: ${event.error?.message ?? 'error'}`));
    if (event.type === 'response.done') pending?.resolve(event.response);
  });
  socket.send(JSON.stringify({ type: 'session.update', session: { type: 'realtime', output_modalities: ['text'], reasoning: { effort: settings.realtime.reasoningEffort }, tracing: null } }));

  const respond = (instructions: string, turn: Turn, input: Item[]): Promise<any> =>
    new Promise((resolve, reject) => {
      pending = { resolve, reject };
      socket.send(
        JSON.stringify({
          type: 'response.create',
          response: { conversation: 'none', output_modalities: ['text'], instructions, tools: realtimeTools(toolList(turn)), tool_choice: 'auto', input },
        }),
      );
    });

  return {
    name: 'realtime',
    async answer(turn, instructions): Promise<Answer> {
      const input = itemsOf(turn);
      const said: string[] = [];
      const tools: string[] = [];
      let costUsd = 0;
      for (let round = 0; round < MAX_ROUNDS; round++) {
        const response = await respond(instructions, turn, input);
        costUsd += realtimeCostUsd(MODEL, response.usage) ?? 0;
        if (response.status !== 'completed') throw new Error(`Realtime ${response.status}: ${JSON.stringify(response.status_details)}`);
        const output: Item[] = response.output ?? [];
        for (const item of output) {
          if (item.type === 'message') {
            const text = (item.content as { text?: string }[]).map((part) => part.text ?? '').join('').trim();
            if (text) {
              said.push(text);
              input.push(message('assistant', text));
            }
          }
        }
        const calls = output.filter((item) => item.type === 'function_call');
        if (calls.length === 0) break;
        for (const call of calls) {
          tools.push(String(call.name));
          const result = runMockTool(turn, String(call.name), JSON.parse(String(call.arguments || '{}')));
          input.push({ type: 'function_call', call_id: call.call_id, name: call.name, arguments: call.arguments });
          input.push({ type: 'function_call_output', call_id: call.call_id, output: JSON.stringify(result) });
        }
      }
      return { text: said.join(' '), tools, costUsd };
    },
    close: () => socket.close(),
  };
}
