// Hlas Báry přes Gemini TTS: delty textu → segmenty (po větách nebo první věta + zbytek, segments/) → streamovaná
// syntéza (src/gemini/tts). Každý segment se začne syntetizovat hned, jak je hotová (souběžně s předchozí),
// do fronty Vonage ale jde v pořadí; 24 → 16 kHz. Rozhraní SpeechChannel ze s2s, takže jde za Realtime
// (`tts=gemini`) i za textový mozek. Zrušení (skákání do řeči) přeruší požadavky i zápis do fronty.
import { Resampler } from '../../../voice-latency/src/audio/resample.ts';
import type { SpeechChannel, SpeechDeps, SpeechWriter } from '../../../voice-s2s/src/speech/azure/speech-writer.ts';
import { gemini } from '../config/gemini.ts';
import { ttsCostUsd, ttsPrewarm, ttsStream, type TtsUsage } from '../gemini/tts/tts-api.ts';
import { segmenterNamed } from './segments/segmenter.ts';

/** `api` vybírá registr ttsStream (generate | interactions | vertex); `region` a `provider` (jen pro log) má Agent Platform. */
export type GeminiVoice = { model: string; voice: string; api: string; split: string; region?: string; provider?: string };

export function geminiChannel({ model, voice, api, split, region, provider = 'gemini' }: GeminiVoice, { enqueue, log }: Pick<SpeechDeps, 'enqueue' | 'log'>): SpeechChannel {
  const stream = ttsStream(api);
  let order: Promise<void> = Promise.resolve();
  let pending = 0;
  void ttsPrewarm(api, model, region).catch((error: Error) => log('tts_prewarm_failed', { reason: error.message }));

  function speak(text: string, responseId: string, signal: AbortSignal): void {
    pending++;
    const startedAt = Date.now();
    const resample = new Resampler(gemini.ttsRate, 16_000);
    const ready: Buffer[] = [];
    let firstByteAt: number | null = null;
    let usage: TtsUsage = { textTokens: 0, audioTokens: 0 };
    let finished = false;
    let wake = null as (() => void) | null;
    void (async () => {
      try {
        const chunks = stream({ model, voice, text, style: gemini.tts.style, ...(region === undefined ? {} : { region }) }, signal);
        let step = await chunks.next();
        for (; !step.done; step = await chunks.next()) {
          firstByteAt ??= Date.now();
          ready.push(resample.push(step.value));
          wake?.();
        }
        usage = step.value;
      } catch (error) {
        if (!signal.aborted) log('tts_error', { provider, reason: (error as Error).message });
      } finally {
        finished = true;
        wake?.();
      }
    })();
    order = order.then(async () => {
      const turnAt = Date.now();
      while (true) {
        for (const pcm of ready.splice(0)) if (!signal.aborted) enqueue(pcm);
        if (finished) break;
        await new Promise<void>((resolve) => (wake = resolve));
        wake = null;
      }
      pending--;
      const cost = ttsCostUsd(model, usage);
      const perChar = text.length === 0 ? null : Math.round((usage.audioTokens / text.length) * 100) / 100;
      log('tts', { provider, model, voice, api, region, response: responseId, chars: text.length, first_byte_ms: firstByteAt && firstByteAt - startedAt, waited_ms: turnAt - startedAt, audio_tokens: usage.audioTokens, tokens_per_char: perChar, aborted: signal.aborted, cost_usd: cost });
      // Zvuku výrazně víc, než odpovídá textu: model nejspíš přidal slova (12. 11.: „listopadu“ navíc za „pátek 20.“).
      if (!signal.aborted && usage.audioTokens > gemini.ttsAnomaly.factor * gemini.ttsAnomaly.tokensPerChar * text.length + gemini.ttsAnomaly.slackTokens) log('tts_anomaly', { provider, model, response: responseId, text, chars: text.length, audio_tokens: usage.audioTokens, tokens_per_char: perChar });
    });
  }

  return {
    begin(responseId): SpeechWriter {
      const chunker = segmenterNamed(split);
      const abort = new AbortController();
      return {
        write: (text) => chunker.push(text).forEach((sentence) => speak(sentence, responseId, abort.signal)),
        end() {
          const rest = chunker.flush();
          if (rest !== null) speak(rest, responseId, abort.signal);
        },
        cancel: () => abort.abort(),
      };
    },
    get pending() {
      return pending > 0;
    },
    close() {},
  };
}
