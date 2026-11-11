// Streamovaný přepis Deepgramem (WebSocket /v1/listen). Parametry podle dokumentace Deepgramu:
// interim_results + utterance_end_ms (min. 1000 ms, vyžaduje interim_results), vad_events, endpointing v ms.
import WebSocket from 'ws';
import { secret } from '../config/env.ts';
import { settings } from '../config/settings.ts';

export type DeepgramWord = { word: string; start: number; end: number; punctuated_word?: string };

export type DeepgramResult = {
  type: 'Results';
  start: number;
  duration: number;
  is_final: boolean;
  speech_final: boolean;
  channel: { alternatives: { transcript: string; confidence: number; words: DeepgramWord[] }[] };
};

export type DeepgramHandlers = {
  result(result: DeepgramResult): void;
  utteranceEnd(lastWordEnd: number): void;
  speechStarted(timestamp: number): void;
  opened(requestId: string | undefined): void;
  failed(reason: string): void;
};

export type DeepgramStream = { send(audio: Buffer): void; close(): void };

export function deepgramUrl(): string {
  const dg = settings.deepgram;
  const params = new URLSearchParams({
    model: dg.model,
    language: dg.language,
    encoding: 'linear16',
    sample_rate: '16000',
    channels: '1',
    interim_results: 'true',
    endpointing: String(dg.endpointingMs),
    utterance_end_ms: String(dg.utteranceEndMs),
    vad_events: 'true',
    punctuate: 'true',
    smart_format: String(dg.smartFormat),
  });
  return `wss://api.deepgram.com/v1/listen?${params}`;
}

export function openDeepgram(handlers: DeepgramHandlers): DeepgramStream {
  const socket = new WebSocket(deepgramUrl(), { headers: { authorization: `Token ${secret('DEEPGRAM_API_KEY')}` } });
  const pending: Buffer[] = [];

  socket.on('upgrade', (response) => handlers.opened(response.headers['dg-request-id'] as string | undefined));
  socket.on('open', () => {
    for (const chunk of pending.splice(0)) socket.send(chunk);
  });
  socket.on('message', (raw, isBinary) => {
    if (isBinary) return;
    const message = JSON.parse(raw.toString()) as { type: string; last_word_end?: number; timestamp?: number };
    if (message.type === 'Results') handlers.result(message as DeepgramResult);
    if (message.type === 'UtteranceEnd') handlers.utteranceEnd(message.last_word_end ?? 0);
    if (message.type === 'SpeechStarted') handlers.speechStarted(message.timestamp ?? 0);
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
}
