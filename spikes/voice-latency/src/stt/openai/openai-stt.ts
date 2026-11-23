// Přepis OpenAI Realtime (transcription session) přes WebSocket podle dokumentace OpenAI:
// wss://api.openai.com/v1/realtime?intent=transcription, session.update typu `transcription`,
// audio/pcm 24 kHz (převzorkováno z 16 kHz), turn_detection null + commit podle vlastního VAD,
// delta = interim, completed = konec promluvy. Klíč OPENAI_API_KEY se čte za běhu a nikam se nevypisuje.
import WebSocket from 'ws';
import { Resampler } from '../../audio/resample.ts';
import { secret } from '../../config/env.ts';
import type { TranscriberFactory } from '../transcriber.ts';
import { TurnVad } from './turn-vad.ts';

type Segment = { start: number; end: number };
type ServerEvent = { type: string; item_id?: string; delta?: string; transcript?: string; error?: { message?: string } };

export function openaiStt(name: string, model: string): TranscriberFactory {
  return {
    name,
    open(handlers, options) {
      const socket = new WebSocket('wss://api.openai.com/v1/realtime?intent=transcription', {
        headers: { authorization: `Bearer ${secret('OPENAI_API_KEY')}` },
      });
      const outbox: string[] = [];
      const send = (event: object) => {
        const json = JSON.stringify(event);
        if (socket.readyState === WebSocket.OPEN) socket.send(json);
        else if (socket.readyState === WebSocket.CONNECTING) outbox.push(json);
      };
      const resampler = new Resampler(16_000, 24_000);
      const append = (frame: Buffer) => send({ type: 'input_audio_buffer.append', audio: resampler.push(frame).toString('base64') });
      const waiting: Segment[] = [];
      const segments = new Map<string, Segment>();
      const partial = new Map<string, string>();
      // Diagnostika #109: počty typů zpráv serveru (bez textu) a delty, které přišly dřív než `committed`.
      const counts = new Map<string, number>();
      let pushedBytes = 0;

      send({
        type: 'session.update',
        session: {
          type: 'transcription',
          audio: {
            input: {
              format: { type: 'audio/pcm', rate: 24_000 },
              transcription: { model, languages: ['cs'], ...(options.hints.length > 0 ? { keywords: options.hints } : {}) },
              turn_detection: null,
            },
          },
        },
      });

      const vad = new TurnVad(options.endpointingMs, {
        started: (preroll) => preroll.forEach(append),
        speech: append,
        ended: (start, end) => {
          waiting.push({ start, end });
          send({ type: 'input_audio_buffer.commit' });
          handlers.note('stt_commit', { audio_start: start, audio_end: end });
        },
      }, options.maxSegmentMs ?? 0);

      socket.on('open', () => {
        handlers.note('stt_open', { model });
        for (const json of outbox.splice(0)) socket.send(json);
      });
      socket.on('message', (raw) => {
        const event = JSON.parse(raw.toString()) as ServerEvent;
        const id = event.item_id ?? '';
        counts.set(event.type, (counts.get(event.type) ?? 0) + 1);
        if (event.type === 'input_audio_buffer.committed') {
          const segment = waiting.shift();
          if (segment !== undefined) segments.set(id, segment);
        }
        const segment = segments.get(id);
        if (event.type === 'conversation.item.input_audio_transcription.delta') {
          const text = (partial.get(id) ?? '') + (event.delta ?? '');
          partial.set(id, text);
          // Delta před commitem (živý model): segment ještě není znám, začátek je začátek řeči ve VAD, konec je audio odeslané dosud.
          const live = segment ?? { start: vad.speechStart ?? 0, end: pushedBytes / 32_000 };
          if (segment === undefined) counts.set('delta_before_commit', (counts.get('delta_before_commit') ?? 0) + 1);
          if (text.trim()) handlers.transcript({ kind: 'interim', text: text.trim(), ...live, endOfUtterance: false });
        }
        if (event.type === 'conversation.item.input_audio_transcription.completed' && segment !== undefined) {
          const text = (event.transcript ?? '').trim();
          if (text) handlers.transcript({ kind: 'final', text, ...segment, endOfUtterance: true });
          else handlers.note('stt_empty', { item_id: id });
          segments.delete(id);
          partial.delete(id);
        }
        if (event.type === 'conversation.item.input_audio_transcription.failed') handlers.note('stt_failed_item', { item_id: id });
        if (event.type === 'error') handlers.failed(`OpenAI STT: ${event.error?.message ?? 'error'}`);
      });
      socket.on('unexpected-response', (_request, response) => handlers.failed(`OpenAI odmítl spojení: HTTP ${response.statusCode}`));
      socket.on('error', (error) => handlers.failed(`OpenAI STT: ${error.message}`));

      return {
        send: (audio) => {
          pushedBytes += audio.length;
          vad.push(audio);
        },
        close: () => {
          handlers.note('stt_event_counts', Object.fromEntries(counts));
          socket.close();
        },
      };
    },
  };
}
