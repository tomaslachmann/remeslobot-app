// Hybrid `tts=azure`: Realtime odpovídá textem (`output_modalities: ["text"]`), text se po větách čte
// Azure TTS (cs-CZ-VlastaNeural, raw 16 kHz, rovnou do Vonage). Syntézu a dělení na věty bere ze
// spikes/voice-latency (jen čtení). Skákání do řeči: zahodit frontu + `clear`, zrušit syntézu
// a `response.cancel`. Textová položka v historii zůstane celá (truncate je jen pro zvuk).
import { SentenceChunker } from '../../../../../voice-latency/src/reply/model/sentences.ts';
import { azureSynth } from '../../../../../voice-latency/src/speech/socket/azure-synth.ts';
import { settings } from '../../../config/settings.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';

export function azureTextOutput({ outbound, label, send, log, spoken }: OutputDeps): VoiceOutput {
  let chunker = new SentenceChunker();
  let abort = new AbortController();
  let chain: Promise<void> = Promise.resolve();
  let activeResponse: string | null = null;
  let pending = 0;
  // TLS handshake k Azure mimo první větu (stejně jako ve voice-latency).
  void azureSynth.prewarm?.().catch((error: Error) => log('tts_prewarm_failed', { reason: error.message }));

  function speak(sentence: string, responseId: string): void {
    const signal = abort.signal;
    pending++;
    chain = chain.then(async () => {
      if (signal.aborted) return;
      const startedAt = Date.now();
      let firstByteAt: number | null = null;
      try {
        for await (const chunk of azureSynth.stream(sentence, { voice: settings.azureTts.voice, signal })) {
          firstByteAt ??= Date.now();
          if (!signal.aborted) outbound.enqueue(chunk, label);
        }
      } catch (error) {
        if (!signal.aborted) log('tts_error', { reason: (error as Error).message });
      } finally {
        pending--;
        const usd = (sentence.length / 1e6) * settings.azureTts.usdPerMillionChars;
        log('tts', { provider: 'azure', response: responseId, chars: sentence.length, first_byte_ms: firstByteAt && firstByteAt - startedAt, aborted: signal.aborted, cost_usd: usd });
      }
    });
  }

  return {
    session: { output_modalities: ['text'] },
    handle(event, at) {
      switch (event.type) {
        case 'response.created':
          activeResponse = String(event.response?.id);
          chunker = new SentenceChunker();
          return false;
        case 'response.done':
          activeResponse = null;
          return false;
        case 'response.output_text.delta':
          for (const sentence of chunker.push(String(event.delta ?? ''))) speak(sentence, String(event.response_id));
          return true;
        case 'response.output_text.done': {
          const rest = chunker.flush();
          if (rest !== null) speak(rest, String(event.response_id));
          spoken(String(event.text ?? ''), String(event.response_id), String(event.item_id), at);
          return true;
        }
        default:
          return false;
      }
    },
    bargeIn(at) {
      if (!outbound.playing && pending === 0 && activeResponse === null) return;
      abort.abort();
      abort = new AbortController();
      chunker = new SentenceChunker();
      const droppedMs = outbound.flush('speech_started');
      if (activeResponse !== null) send({ type: 'response.cancel', response_id: activeResponse });
      log('barge_flush', { at, response: activeResponse, dropped_ms: droppedMs, tts_pending: pending });
    },
  };
}
