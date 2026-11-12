// Gemini TTS přes Interactions API se streamem: události `step.delta` s `delta.type == "audio"` (base64 L16
// 24 kHz), na konci `interaction.complete` s usage po modalitách.
import { gemini } from '../../config/gemini.ts';
import { geminiKey } from '../key.ts';
import { geminiEvents, geminiPost } from '../sse.ts';
import type { TtsRequest, TtsUsage } from './tts-api.ts';

const tokens = (list: { modality?: string; tokens?: number }[] | undefined, modality: string): number =>
  (list ?? []).filter((entry) => entry.modality === modality).reduce((total, entry) => total + (entry.tokens ?? 0), 0);

export async function* interactionsStream({ model, voice, text, style }: TtsRequest, signal?: AbortSignal): AsyncGenerator<Buffer, TtsUsage> {
  const annotations = style === null ? [] : [{ type: 'speech_metadata', style }];
  const body = {
    model,
    stream: true,
    input: [{ type: 'user_input', content: [{ type: 'text', text, annotations }] }],
    generation_config: { speech_config: [{ voice }] },
  };
  let usage: TtsUsage = { textTokens: 0, audioTokens: 0 };
  for await (const event of geminiEvents(await geminiPost(`${gemini.restBase}/interactions`, geminiKey(), body, signal))) {
    if (event.event_type === 'step.delta' && event.delta?.type === 'audio') yield Buffer.from(String(event.delta.data), 'base64');
    const done = event.interaction?.usage;
    if (done !== undefined) usage = { textTokens: tokens(done.input_tokens_by_modality, 'text'), audioTokens: tokens(done.output_tokens_by_modality, 'audio') };
    if (event.event_type === 'error') throw new Error(`Gemini TTS: ${JSON.stringify(event.error).slice(0, 300)}`);
  }
  return usage;
}
