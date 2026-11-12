// Cena jedné odpovědi gpt-realtime z `response.done.usage` podle ceníku v nastavení (za 1M tokenů).
import { settings } from '../../config/settings.ts';

export function realtimeCostUsd(model: string, usage: any): number | null {
  if (usage === undefined || usage === null) return null;
  const price = settings.realtime.usdPerMillion[model];
  if (price === undefined) return null;
  const input = usage.input_token_details ?? {};
  const cached = input.cached_tokens_details ?? {};
  const output = usage.output_token_details ?? {};
  const textIn = (input.text_tokens ?? 0) - (cached.text_tokens ?? 0);
  const audioIn = (input.audio_tokens ?? 0) - (cached.audio_tokens ?? 0);
  const total =
    textIn * price.textIn +
    (cached.text_tokens ?? 0) * price.textCached +
    audioIn * price.audioIn +
    (cached.audio_tokens ?? 0) * price.audioCached +
    (output.text_tokens ?? 0) * price.textOut +
    (output.audio_tokens ?? 0) * price.audioOut;
  return total / 1e6;
}
