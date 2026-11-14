// Local PoC adapter: Vertex/Gemini text -> tracked PCM per response and complete TTS segment.
// The shared voice-google implementation remains unchanged.
import { Resampler } from '../../../voice-latency/src/audio/resample.ts';
import { gemini } from '../../../voice-google/src/config/gemini.ts';
import { ttsCostUsd, ttsPrewarm, ttsStream, type TtsUsage } from '../../../voice-google/src/gemini/tts/tts-api.ts';
import { segmenterNamed } from '../../../voice-google/src/speech/segments/segmenter.ts';
import type { SpeechChannel, SpeechDeps, SpeechWriter } from './azure/speech-writer.ts';
import { cachedPhrase } from './phrase-cache.ts';

export type TrackedGeminiVoice = {
  model: string;
  voice: string;
  api: string;
  split: string;
  region?: string;
  provider?: string;
};

export function trackedGeminiChannel(
  { model, voice, api, split, region, provider = 'gemini' }: TrackedGeminiVoice,
  { enqueue, segmentEnd, log }: Pick<SpeechDeps, 'enqueue' | 'segmentEnd' | 'log'>,
): SpeechChannel {
  const stream = ttsStream(api);
  let order: Promise<void> = Promise.resolve();
  let pending = 0;
  const perResponse = new Map<string, number>();
  let nextSegment = 0;
  void ttsPrewarm(api, model, region).catch((error: Error) => log('tts_prewarm_failed', { reason: error.message }));

  function speak(text: string, responseId: string, signal: AbortSignal): void {
    const segmentId = ++nextSegment;
    pending++;
    perResponse.set(responseId, (perResponse.get(responseId) ?? 0) + 1);
    const startedAt = Date.now();
    const resample = new Resampler(gemini.ttsRate, 16_000);
    const ready: Buffer[] = [];
    let firstByteAt: number | null = null;
    let usage: TtsUsage = { textTokens: 0, audioTokens: 0 };
    let finished = false;
    const waiter = { wake: null as (() => void) | null };
    void (async () => {
      try {
        const chunks = stream({ model, voice, text, style: gemini.tts.style, ...(region === undefined ? {} : { region }) }, signal);
        let step = await chunks.next();
        for (; !step.done; step = await chunks.next()) {
          firstByteAt ??= Date.now();
          ready.push(resample.push(step.value));
          waiter.wake?.();
        }
        usage = step.value;
      } catch (error) {
        if (!signal.aborted) log('tts_error', { provider, response: responseId, reason: (error as Error).message });
      } finally {
        finished = true;
        waiter.wake?.();
      }
    })();
    order = order.then(async () => {
      const turnAt = Date.now();
      try {
        while (true) {
          for (const pcm of ready.splice(0)) if (!signal.aborted) enqueue(pcm, responseId, segmentId);
          if (finished) break;
          await new Promise<void>((resolve) => { waiter.wake = resolve; });
          waiter.wake = null;
        }
        // Mark only complete, non-aborted synthesis. The marker is after all PCM.
        if (!signal.aborted) segmentEnd?.(responseId, segmentId);
      } finally {
        pending--;
        const left = (perResponse.get(responseId) ?? 1) - 1;
        if (left <= 0) perResponse.delete(responseId);
        else perResponse.set(responseId, left);
        const cost = ttsCostUsd(model, usage);
        log('tts', { provider, model, voice, api, region, response: responseId, segment: segmentId,
          chars: text.length, first_byte_ms: firstByteAt && firstByteAt - startedAt,
          waited_ms: turnAt - startedAt, audio_tokens: usage.audioTokens,
          aborted: signal.aborted, cost_usd: cost });
      }
    });
  }

  /** Celá věta jako PCM 16 kHz (bez zrušení: výsledek patří do cache pro další hovory). */
  async function synthesize(text: string): Promise<Buffer> {
    const startedAt = Date.now();
    const resample = new Resampler(gemini.ttsRate, 16_000);
    const parts: Buffer[] = [];
    const chunks = stream({ model, voice, text, style: gemini.tts.style, ...(region === undefined ? {} : { region }) }, new AbortController().signal);
    let step = await chunks.next();
    for (; !step.done; step = await chunks.next()) parts.push(resample.push(step.value));
    log('tts', { provider, model, voice, api, region, response: 'phrase', chars: text.length, synth_ms: Date.now() - startedAt, audio_tokens: step.value.audioTokens, aborted: false, cost_usd: ttsCostUsd(model, step.value) });
    return Buffer.concat(parts);
  }

  /** Pevná věta z kódu: zvuk z cache, do fronty v pořadí s ostatní řečí jako jeden úsek. */
  function phrase(text: string, responseId: string): void {
    const segmentId = ++nextSegment;
    const requestedAt = Date.now();
    pending++;
    const pcm = cachedPhrase(phraseKey(text), () => synthesize(text));
    pcm.catch(() => {});
    order = order.then(async () => {
      try {
        enqueue(await pcm, responseId, segmentId);
        segmentEnd?.(responseId, segmentId);
        log('phrase', { response: responseId, chars: text.length, ready_ms: Date.now() - requestedAt });
      } catch (error) {
        log('tts_error', { provider, response: responseId, reason: (error as Error).message });
      } finally {
        pending--;
      }
    });
  }

  const phraseKey = (text: string): string => [provider, api, model, voice, region ?? '', text].join('|');

  return {
    phrase,
    warm: (texts) => texts.forEach((text) => void cachedPhrase(phraseKey(text), () => synthesize(text)).catch((error: Error) => log('tts_error', { provider, response: 'phrase', reason: error.message }))),
    begin(responseId): SpeechWriter {
      const chunker = segmenterNamed(split);
      const abort = new AbortController();
      let done = false;
      return {
        write(text) { if (!done && !abort.signal.aborted) chunker.push(text).forEach((part) => speak(part, responseId, abort.signal)); },
        end() {
          if (done || abort.signal.aborted) return;
          done = true;
          const remaining = chunker.flush();
          if (remaining !== null) speak(remaining, responseId, abort.signal);
        },
        cancel() { done = true; abort.abort(); },
      };
    },
    get pending() { return pending > 0; },
    pendingFor(responseId) { return (perResponse.get(responseId) ?? 0) > 0; },
    close() {},
  };
}
