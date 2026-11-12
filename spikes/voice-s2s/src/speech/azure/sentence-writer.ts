// `azure=sentence`: delty se skládají do vět (SentenceChunker z voice-latency) a každá věta jde
// samostatným REST požadavkem na Azure TTS (azureSynth z voice-latency, raw 16 kHz). Věty jdou po sobě.
import { SentenceChunker } from '../../../../voice-latency/src/reply/model/sentences.ts';
import { azureSynth } from '../../../../voice-latency/src/speech/socket/azure-synth.ts';
import { settings } from '../../config/settings.ts';
import type { SpeechChannel, SpeechDeps, SpeechWriter } from './speech-writer.ts';

export function sentenceWriter({ enqueue, log }: SpeechDeps): SpeechChannel {
  let chain: Promise<void> = Promise.resolve();
  let pending = 0;
  // TLS handshake k Azure mimo první větu (stejně jako ve voice-latency).
  void azureSynth.prewarm?.().catch((error: Error) => log('tts_prewarm_failed', { reason: error.message }));

  function speak(sentence: string, responseId: string, signal: AbortSignal): void {
    pending++;
    chain = chain.then(async () => {
      if (signal.aborted) return void pending--;
      const startedAt = Date.now();
      let firstByteAt: number | null = null;
      try {
        for await (const chunk of azureSynth.stream(sentence, { voice: settings.azureTts.voice, signal })) {
          firstByteAt ??= Date.now();
          if (!signal.aborted) enqueue(chunk);
        }
      } catch (error) {
        if (!signal.aborted) log('tts_error', { reason: (error as Error).message });
      } finally {
        pending--;
        const usd = (sentence.length / 1e6) * settings.azureTts.usdPerMillionChars;
        log('tts', { provider: 'azure', azure: 'sentence', response: responseId, chars: sentence.length, first_byte_ms: firstByteAt && firstByteAt - startedAt, aborted: signal.aborted, cost_usd: usd });
      }
    });
  }

  return {
    begin(responseId): SpeechWriter {
      const chunker = new SentenceChunker();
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
