// Jeden hovor: připraví se už při /answer (session OpenAI s profilem volajícího, případně pozdrav ve frontě),
// pak se připojí WebSocket od Vonage (nebo testovacího klienta): rámce L16 16 kHz → detektor řeči volajícího
// + zvolený režim; zvuk Báry jde zpět přes OutboundAudio. Zapisuje začátky a konce řeči volajícího
// a skákání do řeči (kdy volající začal mluvit přes Báru a kdy Bára zmlkla).
import type WebSocket from 'ws';
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import { CallerActivity } from '../audio/caller-activity.ts';
import { OutboundAudio } from '../audio/outbound.ts';
import type { CallerProfile } from '../callers/profiles.ts';
import { bargeDetector } from '../barge/barge.ts';
import type { CallOption, ModeSession, VoiceMode } from '../modes/mode.ts';

/** Nejdéle čekáme na rozloučení po end_call. */
const HANGUP_TIMEOUT_MS = 10_000;
/** Rozloučení řeknutá před end_call (Bára se rozloučí a pak zavolá nástroj): zavěsit, až je ticho aspoň tak dlouho. */
const FAREWELL_GAP_MS = 1_500;

export type CallSetup = {
  call: string;
  mode: VoiceMode;
  journal: Journal;
  options: Partial<Record<CallOption, string>>;
  profile: CallerProfile | null;
  callerNumber: string | null;
};

export type PreparedCall = {
  /** Vonage připojil WebSocket. */
  attach(socket: WebSocket): void;
  /** WebSocket nepřišel: zavřít session OpenAI. */
  abandon(): void;
};

export function prepareCall({ call, mode, journal, options, profile, callerNumber }: CallSetup): PreparedCall {
  const preparedAt = Date.now();
  const outbound = new OutboundAudio(journal, call);
  let socket: WebSocket | null = null;
  let hangingUp = false;

  const hangUp = (reason: string) => {
    if (hangingUp) return;
    hangingUp = true;
    const requestedAt = Date.now();
    journal.write({ type: 'hangup_requested', call, reason });
    // Rozloučení buď teprve přijde (výsledek nástroje jde modelu, ten pak mluví), nebo už zní nebo se syntetizuje
    // (Bára se rozloučí a pak zavolá end_call): zavěsit až po řeči Báry, která začala po žádosti, nebo když je
    // po žádosti i po poslední řeči ticho FAREWELL_GAP_MS; nejpozději po HANGUP_TIMEOUT_MS.
    let lastPlayingAt = requestedAt;
    const check = setInterval(() => {
      const now = Date.now();
      if (outbound.playing) lastPlayingAt = now;
      const quiet = !outbound.playing && now - lastPlayingAt > FAREWELL_GAP_MS;
      const spoke = (outbound.lastSpeechStart > requestedAt && !outbound.playing) || quiet;
      if (spoke || now - requestedAt > HANGUP_TIMEOUT_MS) {
        clearInterval(check);
        journal.write({ type: 'hangup', call, after_goodbye: spoke });
        socket?.close(1000, 'end_call');
      }
    }, 100);
  };

  const option = (name: CallOption) => options[name] ?? null;
  const session: ModeSession = mode.open({ call, journal, outbound, hangUp, option, profile, callerNumber });
  const detector = bargeDetector(option('barge'), {
    playing: () => outbound.playing,
    interrupt(at) {
      if (session.interrupt !== undefined) session.interrupt(at);
      else outbound.flush('barge_detector');
    },
    log: (type, data) => journal.write({ type, call, ...data }),
  });

  return {
    attach(ws) {
      socket = ws;
      outbound.attach(ws);
      let frames = 0;
      let barge: { onsetAt: number } | null = null;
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

      journal.write({ type: 'socket_open', call, mode: mode.name, ...options, profile: profile !== null, prepared_ms: Date.now() - preparedAt });
      ws.on('message', (data, isBinary) => {
        if (!isBinary) {
          journal.write({ type: 'socket_text', call, body: data.toString().slice(0, 300) });
          return;
        }
        const now = Date.now();
        const frame = data as Buffer;
        frames++;
        activity.push(frame, now);
        session.audio(frame, now);
        detector.audio(frame);
      });
      ws.on('close', (code) => {
        outbound.stop();
        session.close();
        detector.close();
        journal.write({ type: 'socket_close', call, code, audio_seconds: (frames * 20) / 1000 });
      });
    },
    abandon() {
      outbound.stop();
      session.close();
      detector.close();
      journal.write({ type: 'call_abandoned', call });
    },
  };
}
