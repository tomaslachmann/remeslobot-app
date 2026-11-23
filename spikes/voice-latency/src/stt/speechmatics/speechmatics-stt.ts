// Přepis Speechmatics Realtime přes WebSocket podle https://docs.speechmatics.com/api-ref/realtime-transcription-websocket
// (23. 11. 2026): StartRecognition → RecognitionStarted → binární AddAudio → EndOfStream → EndOfTranscript.
// AddPartialTranscript = rozpracovaná část, AddTranscript = finální část (už se nemění), obojí s časy slov v sekundách.
// Konec promluvy hlásí server (EndOfUtterance po `end_of_utterance_silence_trigger`); segment se skládá z finálních částí.
// Slovník = `additional_vocab` (doporučeno ≤ 1 000). Klíč SPEECHMATICS_API_KEY se čte z prostředí a nikam se nevypisuje.
// SPEECHMATICS_REGION: `eu` (výchozí, eu.rt.speechmatics.com) nebo `global`. Volitelně SPEECHMATICS_MODEL (výchozí `enhanced`)
// a SPEECHMATICS_MAX_DELAY (s, 0,7–4, výchozí 1). SPEECHMATICS_URL přebije adresu (jen pro lokální mock).
import WebSocket from 'ws';
import { secret } from '../../config/env.ts';
import type { TranscriberFactory } from '../transcriber.ts';

export type SmResult = {
  type: 'word' | 'punctuation' | 'entity';
  start_time: number;
  end_time: number;
  attaches_to?: string;
  alternatives: { content: string }[];
};
type ServerMessage = {
  message: string;
  results?: SmResult[];
  type?: string;
  reason?: string;
  code?: number;
};

const MAX_VOCAB = 1000;

/** Text z výsledků: interpunkce se lepí k předchozímu slovu, slova se dělí mezerou. */
export function renderResults(results: readonly SmResult[]): string {
  let text = '';
  for (const result of results) {
    const content = result.alternatives[0]?.content ?? '';
    if (result.type === 'punctuation' && result.attaches_to !== 'next') text += content;
    else text += (text === '' ? '' : ' ') + content;
  }
  return text.trim();
}

export function speechmaticsStt(name: string, defaultModel: string): TranscriberFactory {
  return {
    name,
    open(handlers, options) {
      const region = process.env.SPEECHMATICS_REGION === 'global' ? 'global' : 'eu';
      const socket = new WebSocket(process.env.SPEECHMATICS_URL ?? `wss://${region}.rt.speechmatics.com/v2`, { headers: { authorization: `Bearer ${secret('SPEECHMATICS_API_KEY')}` } });
      const outbox: Buffer[] = [];
      let started = false;
      let seq = 0;
      let segment: SmResult[] = [];
      let closing: ReturnType<typeof setTimeout> | undefined;

      const emitFinal = () => {
        const words = segment.filter((result) => result.type !== 'punctuation');
        const text = renderResults(segment);
        if (text && words.length > 0) {
          handlers.transcript({ kind: 'final', text, start: words[0]!.start_time, end: words[words.length - 1]!.end_time, endOfUtterance: true });
        }
        segment = [];
      };
      const sendAudio = (audio: Buffer) => {
        socket.send(audio);
        seq++;
      };

      socket.on('open', () => {
        const vocab = options.hints.slice(0, MAX_VOCAB).map((content) => ({ content }));
        socket.send(
          JSON.stringify({
            message: 'StartRecognition',
            audio_format: { type: 'raw', encoding: 'pcm_s16le', sample_rate: 16_000 },
            transcription_config: {
              language: 'cs',
              model: process.env.SPEECHMATICS_MODEL ?? defaultModel,
              enable_partials: true,
              max_delay: Number(process.env.SPEECHMATICS_MAX_DELAY ?? 1),
              max_delay_mode: 'flexible',
              ...(vocab.length > 0 ? { additional_vocab: vocab } : {}),
              conversation_config: { end_of_utterance_silence_trigger: Math.min(2, Math.max(0, options.endpointingMs / 1000)) },
            },
          }),
        );
        handlers.note('stt_open', { region, vocab: vocab.length });
      });

      socket.on('message', (raw) => {
        const message = JSON.parse(raw.toString()) as ServerMessage;
        switch (message.message) {
          case 'RecognitionStarted':
            started = true;
            for (const chunk of outbox.splice(0)) sendAudio(chunk);
            break;
          case 'AddPartialTranscript': {
            const text = renderResults([...segment, ...(message.results ?? [])]);
            const words = [...segment, ...(message.results ?? [])].filter((result) => result.type !== 'punctuation');
            if (text && words.length > 0) {
              handlers.transcript({ kind: 'interim', text, start: words[0]!.start_time, end: words[words.length - 1]!.end_time, endOfUtterance: false });
            }
            break;
          }
          case 'AddTranscript':
            segment.push(...(message.results ?? []));
            break;
          case 'EndOfUtterance':
            emitFinal();
            break;
          case 'EndOfTranscript':
            emitFinal();
            socket.close();
            break;
          case 'Error':
            handlers.failed(`Speechmatics: ${message.type ?? ''} ${message.code ?? ''} ${(message.reason ?? '').slice(0, 200)}`.trim());
            break;
        }
      });
      socket.on('unexpected-response', (_request, response) => handlers.failed(`Speechmatics odmítl spojení: HTTP ${response.statusCode}`));
      socket.on('error', (error) => handlers.failed(`Speechmatics STT: ${error.message}`));

      return {
        send(audio) {
          if (socket.readyState !== WebSocket.OPEN && socket.readyState !== WebSocket.CONNECTING) return;
          if (started) sendAudio(audio);
          else outbox.push(audio);
        },
        close() {
          if (socket.readyState === WebSocket.OPEN) socket.send(JSON.stringify({ message: 'EndOfStream', last_seq_no: seq }));
          closing = setTimeout(() => socket.close(), 4000);
          socket.once('close', () => clearTimeout(closing));
        },
      };
    },
  };
}
