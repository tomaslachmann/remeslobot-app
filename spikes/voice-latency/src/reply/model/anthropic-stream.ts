// Streamované volání Messages API Anthropicu stejně jako překladač v apps/api:
// x-api-key, anthropic-version, stream, thinking podle modelu (Haiku 5.5 bez přemýšlení = disabled), úsilí low.
import { secret } from '../../config/env.ts';
import { settings } from '../../config/settings.ts';
import type { ReplyUsage, Turn } from '../reply.ts';

export type StreamEvent = { kind: 'text'; text: string } | { kind: 'usage'; usage: ReplyUsage };

export async function* streamMessage(system: string, messages: readonly Turn[]): AsyncGenerator<StreamEvent> {
  const response = await fetch('https://api.anthropic.com/v1/messages', {
    method: 'POST',
    headers: {
      'x-api-key': secret('ANTHROPIC_API_KEY'),
      'anthropic-version': settings.anthropic.version,
      'content-type': 'application/json',
      accept: 'text/event-stream',
    },
    body: JSON.stringify({
      model: settings.anthropic.model,
      max_tokens: settings.anthropic.maxTokens,
      stream: true,
      system,
      messages,
      thinking: { type: 'disabled' },
      output_config: { effort: 'low' },
    }),
  });
  if (!response.ok || response.body === null) {
    throw new Error(`Anthropic HTTP ${response.status}: ${(await response.text()).slice(0, 300)}`);
  }

  const usage: ReplyUsage = { inputTokens: 0, outputTokens: 0 };
  let buffer = '';
  for await (const chunk of response.body.pipeThrough(new TextDecoderStream())) {
    buffer += chunk;
    let boundary = buffer.indexOf('\n\n');
    while (boundary !== -1) {
      const block = buffer.slice(0, boundary);
      buffer = buffer.slice(boundary + 2);
      boundary = buffer.indexOf('\n\n');
      const data = block.split('\n').find((line) => line.startsWith('data:'));
      if (data === undefined) continue;
      const event = JSON.parse(data.slice(5)) as Record<string, any>;
      if (event.type === 'content_block_delta' && event.delta?.type === 'text_delta') {
        yield { kind: 'text', text: event.delta.text as string };
      }
      if (event.type === 'message_start') usage.inputTokens = event.message?.usage?.input_tokens ?? 0;
      if (event.type === 'message_delta') usage.outputTokens = event.usage?.output_tokens ?? usage.outputTokens;
      if (event.type === 'error') throw new Error(`Anthropic stream: ${event.error?.type ?? 'error'}`);
    }
  }
  yield { kind: 'usage', usage };
}
