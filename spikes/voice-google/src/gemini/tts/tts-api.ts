// Streamovaná syntéza Gemini TTS (`?gtts=`): `interactions` = Interactions API se `stream: true` a stylem
// v anotaci `speech_metadata` (docs/speech-generation), `generate` = streamGenerateContent?alt=sse, styl jako
// systemInstruction. Obě dávají PCM16 24 kHz mono po kouscích; generátor na konci vrátí usage. Varianty v registru.
import { gemini } from '../../config/gemini.ts';
import { generateStream } from './generate.ts';
import { interactionsStream } from './interactions.ts';

export type TtsRequest = { model: string; voice: string; text: string; style: string | null };
export type TtsUsage = { textTokens: number; audioTokens: number };
export type TtsStream = (request: TtsRequest, signal?: AbortSignal) => AsyncGenerator<Buffer, TtsUsage>;

const apis: Record<string, TtsStream> = { interactions: interactionsStream, generate: generateStream };

export function ttsStream(name: string | null): TtsStream {
  const api = apis[name ?? 'generate'];
  if (api === undefined) throw new Error(`Neznámé API Gemini TTS ${name} (${Object.keys(apis).join(', ')})`);
  return api;
}

export function ttsCostUsd(model: string, usage: TtsUsage): number {
  const price = gemini.ttsModels[model];
  return price === undefined ? 0 : (usage.textTokens * price.textIn + usage.audioTokens * price.audioOut) / 1e6;
}
