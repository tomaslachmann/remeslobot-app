// Varianta B (srovnání): syntéza na serveru a zvuk zpátky do WebSocketu Vonage jako binární rámce
// L16 16 kHz po 640 B (20 ms). Vonage zvuk bufferuje a přehrává popořadě (dokumentace WebSockets).
import WebSocket from 'ws';
import type { SpeechOutput } from '../speech.ts';
import { saySynth, type Synthesizer } from './say-synth.ts';

const FRAME_BYTES = 640;

export function socketAudio(synthesize: Synthesizer): SpeechOutput {
  const queuedUntil = new WeakMap<WebSocket, number>();
  return {
    name: 'socket',
    async speak(text, context) {
      const sentAt = Date.now();
      const pcm = await synthesize(text);
      const respondedAt = Date.now();
      let firstAudioAt: number | undefined;
      for (let offset = 0; offset < pcm.length; offset += FRAME_BYTES) {
        if (context.socket.readyState !== WebSocket.OPEN) break;
        const frame = Buffer.alloc(FRAME_BYTES);
        pcm.copy(frame, 0, offset, Math.min(offset + FRAME_BYTES, pcm.length));
        context.socket.send(frame);
        firstAudioAt ??= Date.now();
      }
      const audioMs = (pcm.length / 32_000) * 1000;
      const speakingUntil = Math.max(queuedUntil.get(context.socket) ?? 0, firstAudioAt ?? respondedAt) + audioMs;
      queuedUntil.set(context.socket, speakingUntil);
      return {
        text,
        sent_at: sentAt,
        responded_at: respondedAt,
        speaking_until: speakingUntil,
        ...(firstAudioAt === undefined ? {} : { first_audio_at: firstAudioAt }),
      };
    },
  };
}

export const socketSay = socketAudio(saySynth);
