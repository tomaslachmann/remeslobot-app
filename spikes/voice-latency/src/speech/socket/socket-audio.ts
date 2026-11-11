// Varianta B: syntéza na serveru a zvuk zpátky do WebSocketu Vonage jako binární rámce L16 16 kHz
// po 640 B (20 ms), posílané hned, jak přicházejí ze syntézy. Vonage zvuk bufferuje a přehrává popořadě;
// zpráva {"action":"clear"} frontu zahodí a přehrávání hned zastaví (dokumentace WebSockets) = barge-in.
import WebSocket from 'ws';
import type { SpeechContext, SpeechOutput, SpeechTiming } from '../speech.ts';
import type { Synthesizer } from './synthesizer.ts';

const FRAME_BYTES = 640;
const BYTES_PER_MS = 32;

type SocketState = { queuedUntil: number; running: Set<AbortController>; interruptedExchange: number };

export function socketAudio(name: string, synthesizer: Synthesizer): SpeechOutput {
  const states = new WeakMap<WebSocket, SocketState>();
  /** Předem syntetizované krátké fráze (hlas + text → PCM). */
  const cache = new Map<string, Buffer>();
  const cacheKey = (text: string, voice: string | null) => `${voice ?? ''}|${text}`;
  const audioOf = (text: string, context: SpeechContext, signal: AbortSignal): AsyncIterable<Buffer> => {
    const cached = cache.get(cacheKey(text, context.voice));
    if (cached === undefined) return synthesizer.stream(text, { voice: context.voice, signal });
    return (async function* () {
      yield cached;
    })();
  };
  const stateOf = (socket: WebSocket): SocketState => {
    let state = states.get(socket);
    if (state === undefined) {
      state = { queuedUntil: 0, running: new Set(), interruptedExchange: 0 };
      states.set(socket, state);
    }
    return state;
  };

  const output: SpeechOutput = {
    name,
    async speak(text, context) {
      const { socket } = context;
      const state = stateOf(socket);
      const sentAt = Date.now();
      if (context.exchange <= state.interruptedExchange) {
        return { text, sent_at: sentAt, responded_at: sentAt, speaking_until: sentAt, barge_in: 'skipped' };
      }
      const controller = new AbortController();
      state.running.add(controller);
      let firstByteAt: number | null = null;
      let firstAudioAt: number | null = null;
      let bytes = 0;
      let carry = Buffer.alloc(0);
      const open = () => socket.readyState === WebSocket.OPEN && !controller.signal.aborted;
      const send = (frame: Buffer) => {
        socket.send(frame);
        firstAudioAt ??= Date.now();
        bytes += frame.length;
      };
      try {
        for await (const chunk of audioOf(text, context, controller.signal)) {
          firstByteAt ??= Date.now();
          if (!open()) break;
          const data = carry.length > 0 ? Buffer.concat([carry, chunk]) : chunk;
          const whole = data.length - (data.length % FRAME_BYTES);
          for (let offset = 0; offset < whole; offset += FRAME_BYTES) send(data.subarray(offset, offset + FRAME_BYTES));
          carry = Buffer.from(data.subarray(whole));
        }
        if (carry.length > 0 && open()) send(Buffer.concat([carry, Buffer.alloc(FRAME_BYTES - carry.length)]));
      } catch (error) {
        if (!controller.signal.aborted) throw error;
      } finally {
        state.running.delete(controller);
      }

      const doneAt = Date.now();
      const cut = controller.signal.aborted;
      const audioMs = Math.round(bytes / BYTES_PER_MS);
      const speakingUntil = cut ? doneAt : Math.max(state.queuedUntil, firstAudioAt ?? doneAt) + audioMs;
      if (!cut) state.queuedUntil = speakingUntil;
      const timing: SpeechTiming = {
        text,
        sent_at: sentAt,
        responded_at: firstByteAt ?? doneAt,
        done_at: doneAt,
        audio_ms: audioMs,
        speaking_until: speakingUntil,
      };
      if (firstAudioAt !== null) timing.first_audio_at = firstAudioAt;
      if (cut) timing.barge_in = 'cut';
      return timing;
    },

    async precache(text, voice) {
      const chunks: Buffer[] = [];
      for await (const chunk of synthesizer.stream(text, { voice, signal: AbortSignal.timeout(10_000) })) chunks.push(chunk);
      cache.set(cacheKey(text, voice), Buffer.concat(chunks));
    },

    interrupt(context: SpeechContext) {
      const state = stateOf(context.socket);
      const now = Date.now();
      if (state.queuedUntil <= now && state.running.size === 0) return null;
      if (context.socket.readyState === WebSocket.OPEN) context.socket.send(JSON.stringify({ action: 'clear' }));
      for (const controller of state.running) controller.abort();
      state.queuedUntil = now;
      state.interruptedExchange = context.exchange;
      return Promise.resolve({});
    },
  };
  if (synthesizer.prewarm !== undefined) output.prewarm = synthesizer.prewarm.bind(synthesizer);
  return output;
}
