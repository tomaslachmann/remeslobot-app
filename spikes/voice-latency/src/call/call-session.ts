// Jeden hovor na WebSocketu od Vonage: zvuk → přepis (hlavní stopa + srovnávací) → výměny popořadě.
// Řeč volajícího se nikdy nezahazuje: když mluví do Báry, syntéza se zastaví (barge-in) a promluva
// se zpracuje; promluva začatá během řeči Báry je ve výměně označená `overlap`.
import type WebSocket from 'ws';
import { AudioClock, frameDbfs } from '../audio/clock.ts';
import { settings } from '../config/settings.ts';
import type { Journal } from '../metrics/journal.ts';
import type { ReplyStrategy, Turn } from '../reply/reply.ts';
import type { SpeechContext, SpeechOutput } from '../speech/speech.ts';
import { transcriber } from '../stt/registry.ts';
import { runExchange } from './exchange.ts';
import type { CallOptions } from './options.ts';
import { TranscriptionTrack, type TimedUtterance } from './track.ts';

export type SessionOptions = {
  socket: WebSocket;
  call: string | null;
  options: CallOptions;
  reply: ReplyStrategy;
  speech: SpeechOutput;
  journal: Journal;
};

/** Hlasitost, nad kterou rámec ve WebSocketu bereme jako nástup zvuku po odeslání odpovědi. */
const ONSET_DBFS = -40;
const ONSET_WINDOW_MS = 6_000;

export class CallSession {
  readonly #session: SessionOptions;
  readonly #clock = new AudioClock();
  readonly #tracks: TranscriptionTrack[];
  readonly #history: Turn[] = [];
  #chain: Promise<void> = Promise.resolve();
  #exchanges = 0;
  #speakingFrom = 0;
  #speakingUntil = 0;
  #onsetWatch: { n: number; from: number } | null = null;

  constructor(session: SessionOptions) {
    this.#session = session;
    const { journal, call, options, speech } = session;
    journal.write({ type: 'socket_open', call, ...options, reply: session.reply.name });
    const transcriberSettings = { hints: options.hints ? settings.hints : [], endpointingMs: options.endpointingMs };
    const track = (name: string, primary: boolean) =>
      new TranscriptionTrack({
        factory: transcriber(name),
        settings: transcriberSettings,
        primary,
        clock: this.#clock,
        journal,
        call,
        ...(primary ? { onWords: (text: string) => this.#bargeIn(text), onUtterance: (u: TimedUtterance) => this.#utterance(u) } : {}),
      });
    this.#tracks = [track(options.stt, true), ...options.compare.filter((name) => name !== options.stt).map((name) => track(name, false))];

    const prewarmStart = Date.now();
    speech.prewarm?.().then(
      () => journal.write({ type: 'speech_prewarm', call, ms: Date.now() - prewarmStart }),
      (error: Error) => journal.write({ type: 'speech_prewarm_error', call, reason: error.message }),
    );
    if (options.bridge) {
      for (const phrase of settings.bridgePhrases) {
        speech.precache?.(phrase, options.voice).catch((error: Error) => journal.write({ type: 'precache_error', call, reason: error.message }));
      }
    }

    session.socket.on('message', (data, isBinary) => {
      if (isBinary) this.#audio(data as Buffer);
      else journal.write({ type: 'socket_text', call, body: data.toString().slice(0, 500) });
    });
    session.socket.on('close', (code) => {
      for (const t of this.#tracks) t.close();
      journal.write({ type: 'socket_close', call, code, audio_seconds: this.#clock.seconds, exchanges: this.#exchanges });
    });
  }

  #context(exchange: number): SpeechContext {
    const { call, socket, options } = this.#session;
    return { call, socket, voice: options.voice, exchange };
  }

  #audio(frame: Buffer): void {
    const now = Date.now();
    this.#clock.push(frame.length, now);
    for (const t of this.#tracks) t.send(frame);
    const watch = this.#onsetWatch;
    if (watch === null) return;
    if (now - watch.from > ONSET_WINDOW_MS) {
      this.#onsetWatch = null;
    } else if (frameDbfs(frame) > ONSET_DBFS) {
      this.#session.journal.write({ type: 'ws_onset', call: this.#session.call, n: watch.n, onset_at: now, sent_at: watch.from });
      this.#onsetWatch = null;
    }
  }

  /** Volající mluví, zatímco mluví Bára: syntéza, která to umí, přestane; promluva se pak zpracuje. */
  #bargeIn(heard: string): void {
    const { speech, call, journal } = this.#session;
    const now = Date.now();
    if (speech.interrupt === undefined || now < this.#speakingFrom || now >= this.#speakingUntil) return;
    const stopped = speech.interrupt(this.#context(this.#exchanges));
    if (stopped === null) return;
    journal.write({ type: 'barge_in', call, n: this.#exchanges, heard, speaking_from: this.#speakingFrom });
    stopped.then(
      (result) => journal.write({ type: 'barge_in_stopped', call, n: this.#exchanges, ms: Date.now() - now, ...result }),
      (error: Error) => journal.write({ type: 'barge_in_error', call, reason: error.message }),
    );
    this.#speakingFrom = 0;
    this.#speakingUntil = 0;
  }

  #utterance(utterance: TimedUtterance): void {
    const start = utterance.speechStartAt;
    const overlap = start !== null && start >= this.#speakingFrom && start < this.#speakingUntil;
    const n = ++this.#exchanges;
    this.#chain = this.#chain.then(() => this.#exchange(n, utterance, overlap));
  }

  async #exchange(n: number, utterance: TimedUtterance, overlap: boolean): Promise<void> {
    const { reply, speech, journal, options } = this.#session;
    this.#history.push({ role: 'user', content: utterance.text });
    const phrases = settings.bridgePhrases;
    const outcome = await runExchange(
      {
        reply,
        speech,
        journal,
        context: this.#context(n),
        bridge: options.bridge ? (phrases[(n - 1) % phrases.length] ?? null) : null,
        firstSpeechSent: (at) => {
          this.#speakingFrom = at;
          this.#speakingUntil = Number.MAX_SAFE_INTEGER;
          this.#onsetWatch = { n, from: at };
        },
      },
      { n, utterance, overlap, history: [...this.#history] },
    );
    // Po barge-in (okno vynulované) se okno neobnovuje: zbytek odpovědi se už nepřehrál.
    if (this.#speakingUntil !== 0) this.#speakingUntil = outcome.speakingUntil;
    if (outcome.replyText === null) this.#history.pop();
    else this.#history.push({ role: 'assistant', content: outcome.replyText });
  }
}
