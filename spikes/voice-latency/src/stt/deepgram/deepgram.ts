// Přepis Deepgramem (WebSocket /v1/listen). Parametry podle dokumentace Deepgramu: interim_results
// + utterance_end_ms (min. 1000 ms, vyžaduje interim_results), vad_events, endpointing v ms,
// keyterm (nova-3, opakovaný parametr, max. 500 tokenů).
import WebSocket from 'ws';
import { secret } from '../../config/env.ts';
import { settings } from '../../config/settings.ts';
import type { TranscriberFactory, TranscriberOptions } from '../transcriber.ts';

type DeepgramWord = { word: string; start: number; end: number };

type DeepgramMessage = {
  type: string;
  start?: number;
  duration?: number;
  is_final?: boolean;
  speech_final?: boolean;
  last_word_end?: number;
  timestamp?: number;
  channel?: { alternatives?: { transcript: string; confidence: number; words: DeepgramWord[] }[] };
};

export function deepgramUrl(options: TranscriberOptions): string {
  const dg = settings.deepgram;
  const params = new URLSearchParams({
    model: dg.model,
    language: dg.language,
    encoding: 'linear16',
    sample_rate: '16000',
    channels: '1',
    interim_results: 'true',
    endpointing: String(options.endpointingMs),
    utterance_end_ms: String(dg.utteranceEndMs),
    vad_events: 'true',
    punctuate: 'true',
    smart_format: String(dg.smartFormat),
  });
  for (const term of options.hints) params.append('keyterm', term);
  return `wss://api.deepgram.com/v1/listen?${params}`;
}

export const deepgram: TranscriberFactory = {
  name: 'deepgram',
  open(handlers, options) {
    const socket = new WebSocket(deepgramUrl(options), { headers: { authorization: `Token ${secret('DEEPGRAM_API_KEY')}` } });
    const pending: Buffer[] = [];

    socket.on('upgrade', (response) => handlers.note('stt_open', { request_id: response.headers['dg-request-id'] }));
    socket.on('open', () => {
      for (const chunk of pending.splice(0)) socket.send(chunk);
    });
    socket.on('message', (raw, isBinary) => {
      if (isBinary) return;
      const message = JSON.parse(raw.toString()) as DeepgramMessage;
      if (message.type === 'UtteranceEnd') handlers.utteranceEnd(message.last_word_end ?? 0);
      if (message.type === 'SpeechStarted') handlers.note('stt_speech_started', { audio_at: message.timestamp });
      const alternative = message.channel?.alternatives?.[0];
      if (message.type !== 'Results' || alternative === undefined) return;
      const segmentStart = message.start ?? 0;
      const processedUntil = segmentStart + (message.duration ?? 0);
      if (alternative.transcript === '') {
        // Prázdný speech_final uzavře promluvu složenou z dřívějších finálních kousků.
        if (message.speech_final) handlers.utteranceEnd(processedUntil);
        return;
      }
      handlers.transcript({
        kind: message.is_final ? 'final' : 'interim',
        text: alternative.transcript,
        start: alternative.words[0]?.start ?? segmentStart,
        end: alternative.words.at(-1)?.end ?? processedUntil,
        processedUntil,
        endOfUtterance: message.is_final === true && message.speech_final === true,
        confidence: alternative.confidence,
      });
    });
    socket.on('unexpected-response', (_request, response) => handlers.failed(`Deepgram odmítl spojení: HTTP ${response.statusCode}`));
    socket.on('error', (error) => handlers.failed(`Deepgram: ${error.message}`));

    return {
      send(audio) {
        if (socket.readyState === WebSocket.OPEN) socket.send(audio);
        else if (socket.readyState === WebSocket.CONNECTING) pending.push(audio);
      },
      close() {
        if (socket.readyState === WebSocket.OPEN) socket.send(JSON.stringify({ type: 'CloseStream' }));
        else socket.terminate();
      },
    };
  },
};
