// Jeden hovor na WebSocketu od Vonage (nebo testovacího klienta): rámce L16 16 kHz → detektor řeči
// volajícího + zvolený režim; zvuk Báry jde zpět přes OutboundAudio. Zapisuje začátky a konce řeči
// volajícího a skákání do řeči (kdy volající začal mluvit přes Báru a kdy Bára zmlkla).
import type WebSocket from 'ws';
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { CallerActivity } from '../audio/caller-activity.ts';
import { OutboundAudio } from '../audio/outbound.ts';
import type { CallOption, ModeSession, VoiceMode } from '../modes/mode.ts';

/** Nejdéle čekáme na rozloučení po end_call. */
const HANGUP_TIMEOUT_MS = 10_000;

export type CallOptions = { socket: WebSocket; call: string; mode: VoiceMode; journal: Journal; options: Partial<Record<CallOption, string>> };

export function startCall({ socket, call, mode, journal, options }: CallOptions): void {
  const outbound = new OutboundAudio(socket, journal, call);
  let frames = 0;
  let hangingUp = false;
  let barge: { onsetAt: number } | null = null;

  const hangUp = (reason: string) => {
    if (hangingUp) return;
    hangingUp = true;
    const requestedAt = Date.now();
    journal.write({ type: 'hangup_requested', call, reason });
    // Rozloučení teprve přijde (výsledek nástroje jde modelu, ten pak mluví): zavěsit až po řeči Báry,
    // která začala po žádosti, nebo nejpozději po HANGUP_TIMEOUT_MS.
    const check = setInterval(() => {
      const spoke = outbound.lastSpeechStart > requestedAt && !outbound.playing;
      if (spoke || Date.now() - requestedAt > HANGUP_TIMEOUT_MS) {
        clearInterval(check);
        journal.write({ type: 'hangup', call, after_goodbye: spoke });
        socket.close(1000, 'end_call');
      }
    }, 100);
  };

  const session: ModeSession = mode.open({ call, journal, outbound, hangUp, option: (name) => options[name] ?? null });
  const activity = new CallerActivity({
    started(at) {
      journal.write({ type: 'caller_start', call, at_ms: at, bara_playing: outbound.playing });
      session.callerStarted(at);
      if (outbound.playing && barge === null) {
        barge = { onsetAt: at };
        void outbound.drained().then(() => {
          journal.write({ type: 'barge_in', call, onset_at: at, bara_stopped_at: outbound.lastSpeechEnd });
          barge = null;
        });
      }
    },
    ended(startAt, endAt) {
      journal.write({ type: 'caller_speech', call, start_at: startAt, end_at: endAt });
    },
  });

  journal.write({ type: 'socket_open', call, mode: mode.name, ...options });
  socket.on('message', (data, isBinary) => {
    if (!isBinary) {
      journal.write({ type: 'socket_text', call, body: data.toString().slice(0, 300) });
      return;
    }
    const now = Date.now();
    const frame = data as Buffer;
    frames++;
    activity.push(frame, now);
    session.audio(frame, now);
  });
  socket.on('close', (code) => {
    outbound.stop();
    session.close();
    journal.write({ type: 'socket_close', call, code, audio_seconds: (frames * 20) / 1000 });
  });
}
