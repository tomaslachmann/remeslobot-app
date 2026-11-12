// Gemini TTS přes streamGenerateContent?alt=sse: kousky `candidates[0].content.parts[].inlineData` (L16 24 kHz),
// usage v `usageMetadata` (candidatesTokensDetails). Styl tu nejde: systemInstruction TTS model odmítne
// („Developer instruction is not enabled for this model“) a pokyn v textu přečte nahlas, proto se zahodí.
import { gemini } from '../../config/gemini.ts';
import { geminiKey } from '../key.ts';
import { geminiEvents, googlePost } from '../sse.ts';
import type { TtsStream, TtsUsage } from './tts-api.ts';

type Detail = { modality?: string; tokenCount?: number };
const tokens = (list: Detail[] | undefined, modality: string): number =>
  (list ?? []).filter((entry) => entry.modality === modality).reduce((total, entry) => total + (entry.tokenCount ?? 0), 0);

/** Kde a jak se volá streamGenerateContent: Gemini API a Agent Platform (vertex.ts) se liší jen URL, hlavičkami a tvarem `voiceConfig`. */
export type GenerateTarget = { url: string; headers: Record<string, string>; voiceConfig: unknown; /** Dodatečná pole části textu, např. `speechMetadata.style` (Agent Platform). */ partExtras?: Record<string, unknown> };

/** Jazyk řeči vždy česky: bez něj model u krátkých vět tipuje jazyk sám (slovenský nebo ukrajinský přízvuk, 13. 11.). */
export const SPEECH_LANGUAGE = 'cs-CZ';

export async function* streamGenerate({ url, headers, voiceConfig, partExtras = {} }: GenerateTarget, text: string, signal?: AbortSignal): AsyncGenerator<Buffer, TtsUsage> {
  const body = { contents: [{ role: 'user', parts: [{ text, ...partExtras }] }], generationConfig: { responseModalities: ['AUDIO'], speechConfig: { voiceConfig, languageCode: SPEECH_LANGUAGE } } };
  let usage: TtsUsage = { textTokens: 0, audioTokens: 0 };
  for await (const event of geminiEvents(await googlePost(url, headers, body, signal))) {
    for (const part of event.candidates?.[0]?.content?.parts ?? []) {
      if (typeof part.inlineData?.data === 'string') yield Buffer.from(part.inlineData.data, 'base64');
    }
    const meta = event.usageMetadata;
    if (meta !== undefined) usage = { textTokens: tokens(meta.promptTokensDetails, 'TEXT'), audioTokens: tokens(meta.candidatesTokensDetails, 'AUDIO') };
  }
  return usage;
}

export const generateStream: TtsStream = ({ model, voice, text }, signal) =>
  streamGenerate({ url: `${gemini.restBase}/models/${model}:streamGenerateContent?alt=sse`, headers: { 'x-goog-api-key': geminiKey() }, voiceConfig: { prebuiltVoiceConfig: { voiceName: voice } } }, text, signal);
