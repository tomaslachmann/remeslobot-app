// Složení streamu Messages API zpět do bloků obsahu (text, tool_use, thinking s podpisem), aby šly
// vrátit do historie beze změny; textové delty jdou průběžně ven. Usage z message_start a message_delta.
import { sseEvents } from '../sse.ts';

export type Block = { type: string; [key: string]: unknown };
export type AnthropicUsage = { input_tokens: number; output_tokens: number; cache_read_input_tokens: number; cache_creation_input_tokens: number };
export type MessageResult = { blocks: Block[]; usage: AnthropicUsage; stopReason: string | null };

export async function readMessageStream(body: ReadableStream<any>, onText: (delta: string) => void): Promise<MessageResult> {
  const blocks: Block[] = [];
  const json: string[] = [];
  const usage: AnthropicUsage = { input_tokens: 0, output_tokens: 0, cache_read_input_tokens: 0, cache_creation_input_tokens: 0 };
  let stopReason: string | null = null;
  for await (const event of sseEvents(body)) {
    switch (event.type) {
      case 'message_start':
        Object.assign(usage, pickUsage(event.message?.usage));
        break;
      case 'content_block_start':
        blocks[event.index] = { ...event.content_block };
        json[event.index] = '';
        break;
      case 'content_block_delta': {
        const block = blocks[event.index]!;
        const delta = event.delta ?? {};
        if (delta.type === 'text_delta') {
          block.text = `${String(block.text ?? '')}${delta.text}`;
          onText(String(delta.text));
        }
        if (delta.type === 'input_json_delta') json[event.index] += String(delta.partial_json ?? '');
        if (delta.type === 'thinking_delta') block.thinking = `${String(block.thinking ?? '')}${delta.thinking}`;
        if (delta.type === 'signature_delta') block.signature = delta.signature;
        break;
      }
      case 'content_block_stop':
        if (blocks[event.index]?.type === 'tool_use') blocks[event.index]!.input = JSON.parse(json[event.index] || '{}');
        break;
      case 'message_delta':
        stopReason = event.delta?.stop_reason ?? stopReason;
        Object.assign(usage, pickUsage(event.usage));
        break;
      case 'error':
        throw new Error(`Anthropic stream: ${event.error?.type ?? 'error'} ${event.error?.message ?? ''}`.trim());
    }
  }
  // Prázdný text blok API zpět nepřijme.
  return { blocks: blocks.filter((block) => block.type !== 'text' || String(block.text ?? '') !== ''), usage, stopReason };
}

const pickUsage = (raw: Record<string, unknown> | undefined): Partial<AnthropicUsage> =>
  Object.fromEntries(Object.entries(raw ?? {}).filter(([key, value]) => typeof value === 'number' && key.endsWith('tokens')));
