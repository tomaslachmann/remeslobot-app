// TTS modely Gemini API přes Interactions API (speech-generation): text s anotací stylu `speech_metadata`
// (styl model nečte nahlas, na rozdíl od pokynu v textu), výstup raw L16 24 kHz mono.
import { gemini } from '../config/gemini.ts';
import { geminiKey } from './key.ts';

export type TtsResult = { pcm: Buffer; textTokens: number; audioTokens: number; usd: number };

const tokensOf = (list: { modality?: string; tokens?: number }[] | undefined, modality: string): number =>
  (list ?? []).filter((entry) => entry.modality === modality).reduce((total, entry) => total + (entry.tokens ?? 0), 0);

export async function synthesize(model: string, voice: string, text: string, style: string): Promise<TtsResult> {
  const body = {
    model,
    input: [{ type: 'user_input', content: [{ type: 'text', text, annotations: [{ type: 'speech_metadata', style }] }] }],
    response_format: { type: 'audio', mime_type: 'audio/l16', sample_rate: gemini.ttsRate },
    generation_config: { speech_config: [{ voice }] },
  };
  const response = await fetch(`${gemini.restBase}/interactions`, {
    method: 'POST',
    headers: { 'x-goog-api-key': geminiKey(), 'content-type': 'application/json' },
    body: JSON.stringify(body),
  });
  const json: any = await response.json();
  if (!response.ok) throw new Error(`TTS HTTP ${response.status}: ${JSON.stringify(json).slice(0, 300)}`);
  const audio = (json.steps ?? []).flatMap((step: any) => step.content ?? []).filter((part: any) => part.type === 'audio');
  const pcm = Buffer.concat(audio.map((part: any) => Buffer.from(String(part.data), 'base64')));
  const textTokens = tokensOf(json.usage?.input_tokens_by_modality, 'text');
  const audioTokens = tokensOf(json.usage?.output_tokens_by_modality, 'audio');
  const price = gemini.ttsModels[model];
  const usd = price === undefined ? 0 : (textTokens * price.textIn + audioTokens * price.audioOut) / 1e6;
  return { pcm, textTokens, audioTokens, usd };
}
